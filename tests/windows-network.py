"""Check alternate IPv4 origins using the installed Windows server."""
from http.client import HTTPConnection
import ipaddress
import json
import os
from pathlib import Path
import re
import sys
from urllib.parse import urlsplit

from playwright.sync_api import expect, sync_playwright

fixture = json.loads(Path(sys.argv[1]).read_text(encoding='ascii'))
addresses = re.findall(r'http://(?:\d{1,3}\.){3}\d{1,3}:\d+',
                       Path(sys.argv[2]).read_text(encoding='utf-8-sig'))
local, *network = addresses
# The Linux development smoke test uses a second loopback address, while Windows uses a NIC address.
assert urlsplit(local).hostname == '127.0.0.1'
assert network and all(urlsplit(url).port == urlsplit(local).port for url in network)
for url in network:
    ipaddress.IPv4Address(urlsplit(url).hostname)

connection = HTTPConnection(urlsplit(local).hostname, urlsplit(local).port)
try:
    connection.request('GET', '/login/index.php', headers={'Host': 'other.invalid:8080'})
    assert connection.getresponse().status == 421
finally:
    connection.close()

with sync_playwright() as runner:
    browser = runner.chromium.launch(executable_path=os.getenv('SEAVAN_CHROMIUM_EXECUTABLE') or None)
    # Fetch loopback first so the same cached stylesheet is reused at another address.
    warmup = browser.new_page()
    warmup.goto(local + '/login/index.php')
    expect(warmup.locator('#loginbtn')).to_be_visible()
    warmup.close()

    page = browser.new_page(viewport={'width': 390, 'height': 820})
    base = network[0]
    page.goto(base + '/login/index.php')
    expect(page.locator('#login')).to_have_attribute('action', base + '/login/index.php')
    cookie_help = page.locator('.sa-login-cookie')
    expect(cookie_help).not_to_have_attribute('open', '')
    cookie_help.locator('summary').click()
    expect(cookie_help).to_have_attribute('open', '')
    expect(cookie_help.locator('.sa-login-cookie-copy')).to_contain_text('MoodleSession')
    assert page.evaluate('document.documentElement.scrollWidth <= innerWidth + 1')
    cookie_help.locator('summary').click()

    for protected in ('/config.php', '/admin/cli/cron.php'):
        assert page.request.get(base + protected).status == 404

    styles = page.locator('link[href*="/theme/styles.php"]').first
    request = page.request.get(styles.get_attribute('href'))
    assert request.ok, (request.status, request.url)
    assert 'http://127.0.0.1:' not in request.text()

    page.locator('#username').fill('admin')
    page.locator('#password').fill(os.environ['SEAVAN_TEST_PASSWORD'])
    page.locator('#loginbtn').click()
    page.wait_for_url(lambda url: '/login/index.php' not in url)
    assert page.url.startswith(base + '/'), page.url
    page.goto(base + '/course/view.php?id=' + str(fixture['course']))
    media_statuses = []
    page.on('response', lambda response: media_statuses.append(response.status)
            if response.request.resource_type == 'media' else None)
    page.locator('#region-main').get_by_role('link', name=re.compile('02 - Browser')).first.click()
    expect(page).to_have_url(re.compile(re.escape(base) + r'/local/seavanmedia/view\.php\?'))
    player = page.locator('#sam-player')
    expect(player).to_be_visible()
    try:
        page.wait_for_function("""() => {
            const video = document.querySelector('.sam-player-wrap video');
            return video && Number.isFinite(video.duration) && video.duration > 0;
        }""", timeout=25000)
    except Exception as error:
        raise AssertionError(f'Protected player could not load its video on {base}. Media responses: {media_statuses}') from error
    assert 206 in media_statuses, media_statuses
    source = page.locator('.sam-player-wrap video').evaluate('video => video.currentSrc')
    assert page.evaluate("""async source => (await fetch(source, {headers: {Range: 'bytes=0-15'}})).status""", source) == 404
    print(f'PASS: login, cookie help, same-address course links and protected media via {base}.', flush=True)
