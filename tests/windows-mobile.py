"""Verify phone playback and separate administrative controls on the native LAN origin."""
import json
import os
from pathlib import Path
import re
import sys
from urllib.parse import urlencode

from playwright.sync_api import expect, sync_playwright

fixture = json.loads(Path(sys.argv[1]).read_text(encoding='ascii'))
addresses = re.findall(r'http://(?:\d{1,3}\.){3}\d{1,3}:\d+',
                       Path(sys.argv[2]).read_text(encoding='utf-8-sig'))
local, base, *_ = addresses
video_url = base + '/local/seavanmedia/view.php?' + urlencode({'id': fixture['course'], 'file': fixture['webmkey']})
apple = {
    'User-Agent': 'AppleCoreMedia/1.0.0.22A3354 (iPhone; U; CPU OS 18_0 like Mac OS X; en_us)',
    'Accept': '*/*', 'Accept-Encoding': 'identity', 'Range': 'bytes=0-1',
}


def login(page, username, password, origin=base):
    page.goto(origin + '/login/index.php')
    page.locator('#username').fill(username)
    page.locator('#password').fill(password)
    page.locator('#loginbtn').click()
    page.wait_for_url(lambda url: '/login/index.php' not in url)


def notifications(page):
    area = page.locator('#nav-notification-popover-container')
    area.locator('[data-region="popover-region-toggle"]').click()
    panel = area.locator('.popover-region-container')
    expect(panel).to_be_visible()
    assert panel.evaluate("""panel => {
        const {left, right, top, width} = panel.getBoundingClientRect();
        const point = document.elementFromPoint(left + width / 2, top + 10);
        return left >= 0 && right <= innerWidth + 1 && panel.contains(point);
    }"""), 'Notifications are clipped or covered by the Academy navigation.'


with sync_playwright() as playwright:
    browser = playwright.chromium.launch()
    phone = browser.new_page(**playwright.devices['Pixel 7'])
    phone.goto(base + '/login/index.php')
    assert phone.locator('.seavan-login-story').evaluate(
        "element => getComputedStyle(element).backgroundColor") == 'rgb(23, 53, 89)'
    login(phone, 'CI-LEARNER', 'Ci-Test-Only!2026')
    phone.goto(video_url)
    player = phone.locator('#sam-player')
    expect(player).to_have_attribute('data-seavan-engine', 'native')
    expect(phone.locator('.sa-mobile-menu summary')).to_have_attribute('aria-label', 'منوی فراگیر')
    player.evaluate('async video => {video.muted = true; await video.play()}')
    phone.wait_for_function("document.querySelector('#sam-player').currentTime > 0.5")
    stream = player.evaluate('video => video.currentSrc')
    initial = phone.request.get(stream, headers=apple, max_redirects=0)
    assert initial.status == 206 and len(initial.body()) == 2, initial.status
    assert phone.request.get(stream, headers=apple | {'Sec-Fetch-Mode': 'navigate'}, max_redirects=0).status == 404
    assert phone.request.get(stream, headers=apple | {'Referer': base + '/my/'}, max_redirects=0).status == 404

    admin = browser.new_page(viewport={'width': 1280, 'height': 850})
    login(admin, 'ADMIN', os.environ['SEAVAN_TEST_PASSWORD'])
    admin.goto(base + '/my/index.php')
    expect(admin.get_by_role('heading', name='مرکز مدیریت', exact=True)).to_be_visible()
    rail = admin.locator('.sa-rail')
    expect(rail.get_by_role('link', name='درخواست‌های عضویت')).to_be_visible()
    expect(rail.get_by_role('link', name='درخواست‌های دانلود')).to_be_visible()
    expect(rail.get_by_role('link', name='درخواست‌های آموزش و پیام‌ها')).to_be_visible()
    expect(rail.get_by_role('link', name='یادگیری من')).to_have_count(0)
    expect(admin.locator('.sa-hub-section').first.get_by_role('heading', name='درخواست‌ها')).to_be_visible()
    assert admin.request.get(stream, headers=apple, max_redirects=0).status == 404
    notifications(admin)
    admin.set_viewport_size({'width': 390, 'height': 844})
    admin.reload()
    admin.locator('.sa-mobile-menu summary').click()
    expect(admin.locator('.sa-mobile-menu').get_by_role('link', name='درخواست‌های عضویت')).to_be_visible()
    notifications(admin)

    admin.goto(local + '/user/editadvanced.php?id=-1')
    form = admin.locator('form.mform')
    form.locator('#id_username').fill('MiXeD.Mobile')
    form.locator('#id_firstname').fill('Mobile')
    form.locator('#id_lastname').fill('Fixture')
    form.locator('#id_email').fill('mobile-fixture@example.invalid')
    form.locator('#id_newpassword').evaluate("""field => {
        field.value = 'abcdefgh';
        field.dispatchEvent(new Event('input', {bubbles: true}));
        field.dispatchEvent(new Event('change', {bubbles: true}));
    }""")
    form.locator('#id_submitbutton').click()
    expect(admin).to_have_url(re.compile(r'/admin/user\.php'))
    newlearner = browser.new_page()
    login(newlearner, 'MIXED.MOBILE', 'abcdefgh', local)
    expect(newlearner.locator('.sa-rail').get_by_role('link', name='یادگیری من')).to_be_visible()

print('PASS: phone playback, private Apple media ranges, notification layering, role navigation and an eight-character mixed-case account.')
