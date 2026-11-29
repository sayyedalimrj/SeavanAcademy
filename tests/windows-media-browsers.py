"""Exercise the active Moodle player with real browser media requests and late seeks."""
import json
import os
import sys
from urllib.parse import urlencode

from playwright.sync_api import sync_playwright

base = os.getenv('SEAVAN_TEST_URL', 'http://127.0.0.1:8080')
with open(sys.argv[1], encoding='ascii') as source:
    fixture = json.load(source)
assert fixture['seekkey'], 'Expected a media fixture larger than one protected response'


def probe(browser, engine):
    page = browser.new_page()
    page.goto(base + '/login/index.php')
    page.locator('#username').fill('admin')
    page.locator('#password').fill(os.environ['SEAVAN_TEST_PASSWORD'])
    page.locator('#loginbtn').click()
    page.wait_for_url(lambda url: '/login/index.php' not in url)
    if os.getenv('SEAVAN_TEST_URL'):
        page.goto(f"{base}/course/view.php?id={fixture['course']}")
        lesson = page.get_by_role('link', name='02 - Browser', exact=False).first
        assert lesson.is_visible()
        lesson.click()
        page.wait_for_url(f'{base}/local/seavanmedia/view.php?**')
    view = base + '/local/seavanmedia/view.php?'
    page.goto(view + urlencode({'id': fixture['other'], 'file': fixture['seekkey'], 'native': 1}))
    player = page.locator('#sam-player')
    page.wait_for_function("document.querySelector('#sam-player').duration > 90")
    mediaurl = player.locator('source').get_attribute('src')
    headers = {'Referer': page.url, 'Sec-Fetch-Dest': 'audio', 'Sec-Fetch-Site': 'same-origin', 'Range': 'bytes=0-'}
    limited = page.request.get(mediaurl, headers=headers)
    assert limited.status == 206 and len(limited.body()) == 8 * 1024 * 1024, limited.status
    assert int(limited.headers['content-range'].split('/')[-1]) > len(limited.body())
    player.evaluate('(media) => { media.currentTime = 80; media.muted = true; }')
    player.evaluate('(media) => media.play()')
    page.wait_for_function("document.querySelector('#sam-player').currentTime > 80.25", timeout=20000)
    page.goto(view + urlencode({'id': fixture['course'], 'file': fixture['webmkey']}))
    # This is the normal Video.js entry point, with the browser's native HTML5 decoding.
    page.wait_for_function("document.querySelector('.sam-player-wrap video')?.readyState >= 1", timeout=20000)
    video = page.locator('.sam-player-wrap video').first
    video.evaluate('(media) => { media.muted = true; return media.play(); }')
    page.wait_for_function("document.querySelector('.sam-player-wrap video').currentTime > 0.5")
    print(f'PASS: {engine} played regular protected video and sought into long protected media.', flush=True)


with sync_playwright() as test:
    for engine in ('chromium', 'firefox'):
        browser = getattr(test, engine).launch()
        probe(browser, engine)
        browser.close()
