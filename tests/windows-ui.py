"""Check the Academy theme against Moodle's native Windows pages."""
import json
import os
import re
import sys

from playwright.sync_api import expect, sync_playwright

base = 'http://127.0.0.1:8080'
course = json.load(open(sys.argv[1]))['course']

with sync_playwright() as test:
    browser = test.chromium.launch()
    admin = browser.new_page(viewport={'width': 1440, 'height': 960})
    admin.goto(base + '/login/index.php')
    admin.locator('#username').fill('admin')
    admin.locator('#password').fill(os.environ['SEAVAN_TEST_PASSWORD'])
    admin.locator('#loginbtn').click()
    admin.wait_for_url(lambda url: '/login/index.php' not in url)
    admin.goto(base + '/local/seavan/index.php?view=manage')
    expect(admin.get_by_role('navigation', name='منوی مدیریت آکادمی')).to_be_visible()
    expect(admin.locator('.sa-hub-section')).to_have_count(7)
    expect(admin.locator('.sa-hub-requests .sa-hub-card')).to_have_count(3)
    first = admin.locator('.sa-hub-section:not(.sa-hub-requests) .sa-hub-card').first
    expect(first).to_be_visible()
    box = first.bounding_box()
    assert abs(box['width'] - box['height']) < 2, box
    assert admin.locator('.sa-rail').evaluate('(rail) => getComputedStyle(rail).position') == 'fixed'
    admin.screenshot(path='seavan-management.png')

    for route, selector in [
        ('/admin/user.php', '.generaltable'),
        ('/user/editadvanced.php?id=-1', '#id_firstname'),
        ('/user/profile.php', '.profile_tree .node_category'),
        ('/user/edit.php', '#id_firstname'),
        ('/user/preferences.php', '#region-main'),
        ('/message/notificationpreferences.php', '#region-main'),
        ('/admin/settings.php?section=messages', '#region-main'),
        ('/calendar/view.php?view=month', '.calendarwrapper'),
        (f'/group/index.php?id={course}', '#region-main'),
        (f'/user/index.php?id={course}', '#participantsform'),
        (f'/course/view.php?id={course}', '.course-content'),
        (f'/grade/report/grader/index.php?id={course}', '#region-main'),
    ]:
        response = admin.goto(base + route)
        assert response.status == 200, (route, response.status, admin.locator("body").inner_text())
        expect(admin.locator('body')).to_have_class(re.compile(r'\bsa-native\b'))
        expect(admin.locator(selector).first).to_be_visible()
        expect(admin.locator('.sa-rail')).to_be_visible()
    admin.goto(base + '/user/editadvanced.php?id=-1')
    expect(admin.get_by_role('heading', name='ساخت حساب همکار')).to_be_visible()
    admin.screenshot(path='seavan-user-form.png')
    admin.locator('[data-sa-theme-toggle]').click()
    expect(admin.locator('body')).to_have_class(re.compile(r'\bsa-dark\b'))
    admin.goto(base + '/user/profile.php')
    expect(admin.locator('body')).to_have_class(re.compile(r'\bsa-dark\b'))
    expect(admin.get_by_role('navigation', name='عملیات حساب کاربری')).to_be_visible()

    admin.set_viewport_size({'width': 390, 'height': 844})
    admin.goto(base + '/user/editadvanced.php?id=-1')
    expect(admin.locator('.sa-rail')).to_be_hidden()
    admin.locator('.sa-mobile-menu summary').click()
    expect(admin.get_by_role('navigation', name='منوی مدیریت آکادمی').get_by_role('link', name='مرکز مدیریت')).to_be_visible()
    admin.locator('.sa-mobile-menu summary').click()
    assert admin.evaluate('document.documentElement.scrollWidth <= innerWidth + 2')
    print('PASS: real Moodle navigation, native forms, profile cards, square dashboard cards, persisted dark mode and mobile layout.')
