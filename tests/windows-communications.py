"""Exercise the native Moodle inbox, group privacy and Academy operational tools."""
import csv
from io import StringIO
import json
import os
import re
import sys
from urllib.parse import urlencode
from uuid import uuid4

from playwright.sync_api import expect, sync_playwright


base = 'http://127.0.0.1:8080'
media = base + '/local/seavanmedia'
course = json.load(open(sys.argv[1], encoding='ascii'))
people = json.load(open(sys.argv[2], encoding='ascii'))
communication = f"{media}/communication.php?id={course['course']}"
group = f"{base}/message/index.php?convid={people['group']}"
inbox = '[data-region="message-index"]'
message = inbox + ' [data-region="message"]'
test_password = 'Ci-Test-Only!2026'
run = uuid4().hex[:8]
private_message = f'پیام خصوصی آکادمی از مدیر {run}'
private_reply = f'پاسخ فراگیر به مدیر {run}'
group_message = f'پیام گروهی خصوصی واحد آموزش {run}'


def login(page, username, password=test_password):
    page.goto(base + '/login/index.php?lang=fa')
    page.locator('#username').fill(username)
    page.locator('#password').fill(password)
    page.locator('#loginbtn').click()
    page.wait_for_url(lambda url: '/login/index.php' not in url, wait_until='domcontentloaded')


def send(page, text):
    app = page.locator(inbox)
    composer = app.locator('[data-region="send-message-txt"]:visible')
    composer.fill(text)
    app.locator('[data-action="send-message"]:visible').click()
    expect(page.locator(message).filter(has_text=text)).to_be_visible()


with sync_playwright() as test:
    chromium_path = os.getenv('SEAVAN_CHROMIUM_EXECUTABLE') or None
    browser = test.chromium.launch(executable_path=chromium_path)
    manager = browser.new_page(viewport={'width': 1440, 'height': 900})
    learner = browser.new_page()
    colleague = browser.new_page()
    login(manager, 'admin', os.environ['SEAVAN_TEST_PASSWORD'])
    login(learner, 'ci-learner')
    login(colleague, 'ci-unstarted')

    manager.goto(f"{base}/message/index.php?id={people['learner']}")
    expect(manager.get_by_role('heading', name='پیام‌رسان')).to_be_visible()
    expect(manager.get_by_role('link', name='درخواست‌های مخاطب', exact=True)).to_be_visible()
    expect(manager.get_by_role('link', name='تنظیم اعلان‌ها', exact=True)).to_be_visible()
    send(manager, private_message)
    manager.screenshot(path='seavan-inbox.png')
    learner.goto(f"{base}/message/index.php?id={people['admin']}")
    expect(learner.locator(message).filter(has_text=private_message)).to_be_visible()
    send(learner, private_reply)
    manager.reload()
    expect(manager.locator(message).filter(has_text=private_reply)).to_be_visible()
    manager.goto(base + '/message/index.php?view=contactrequests')
    expect(manager.locator(inbox + ' [data-region="view-contacts"]:visible').first).to_be_visible()
    keyboard_setting = manager.get_by_role('link', name='تنظیم اعلان‌ها', exact=True)
    keyboard_setting.click()
    expect(manager).to_have_url(base + '/message/notificationpreferences.php')
    expect(manager.get_by_role('rowheader', name=re.compile('^(Course access decisions|نتیجهٔ درخواست دسترسی به دوره)$'))).to_be_visible()
    print('PASS: two-way Moodle private messaging, recipient history, contact requests and notification settings.', flush=True)

    learner.goto(communication)
    expect(learner.get_by_role('heading', name='ارتباطات دوره')).to_be_visible()
    expect(learner.locator('[data-communication="announcements"]').first).to_be_visible()
    expect(learner.locator('[data-communication="manage-groups"]')).to_have_count(0)
    learner.get_by_role('link', name='CI Training Group باز کردن گفت‌وگوی گروه').click()
    expect(learner).to_have_url(group)
    send(learner, group_message)
    manager.goto(group)
    expect(manager.locator(message).filter(has_text=group_message)).to_be_visible()
    colleague.goto(communication)
    expect(colleague.locator('[data-communication="group"]')).to_have_count(0)
    colleague.goto(group)
    expect(colleague.locator(message).filter(has_text=group_message)).to_have_count(0)
    expect(colleague.locator(inbox + ' [data-region="send-message-txt"]:visible')).to_have_count(0)
    print('PASS: actual Moodle group conversation is visible to members only; course announcements are discoverable.', flush=True)

    learner.set_viewport_size({'width': 390, 'height': 844})
    learner.goto(group)
    expect(learner.locator(message).filter(has_text=group_message)).to_be_visible()
    learner.locator('[data-sa-theme-toggle]').click()
    expect(learner.locator('body.sa-dark.dir-rtl')).to_be_visible()
    expect(learner.locator(inbox + ' .conversationcontainer')).to_be_hidden()
    composer = learner.locator(inbox + ' [data-region="send-message-txt"]:visible')
    expect(composer).to_be_visible()
    assert composer.evaluate(
        '(el) => getComputedStyle(el).backgroundColor !== "rgb(244, 246, 243)"'
    )
    assert learner.evaluate('document.documentElement.scrollWidth <= innerWidth + 2')
    learner.screenshot(path='seavan-inbox-mobile.png')
    learner.get_by_role('link', name='همهٔ گفت‌وگوها', exact=True).click()
    expect(learner.locator(inbox + ' .conversationcontainer')).to_be_visible()

    manager.goto(communication)
    expect(manager.locator('[data-communication="manage-groups"]')).to_be_visible()
    expect(manager.locator('[data-communication="bulk"]')).to_be_visible()
    watch = f"{media}/report.php?course={course['course']}"
    manager.goto(watch)
    with manager.expect_download() as saved:
        manager.get_by_role('button', name='دانلود گزارش CSV').click()
    with saved.value.path().open(encoding='utf-8-sig') as exported:
        records = {row[0]: row[1:] for row in csv.reader(StringIO(exported.read()))}
    assert records['CI Report Empty'] == ['0', '2'], records
    summary = manager.locator('.sa-watching-summary')
    for participant in ('CI Learner', 'CI Unstarted'):
        row = summary.get_by_role('row').filter(has_text=participant)
        displayed = row.get_by_role('cell').nth(1).inner_text().strip().removesuffix('٪')
        assert records[participant] == [displayed, '2'], records
    assert float(records['CI Learner'][0]) > 0, records
    assert 'attachment' not in learner.request.get(watch + '&export=1').headers.get('content-disposition', '')
    print('PASS: mobile RTL chat, manager tools and permission-bound Excel-readable CSV, including zero percent.', flush=True)

    enrolment = media + '/enrolrequests.php?' + urlencode({'id': course['other']})
    learner.goto(enrolment)
    learner.get_by_role('button', name='ارسال درخواست عضویت').click()
    manager.goto(media + '/enrolrequests.php?manage=1')
    row = manager.get_by_role('row').filter(has_text='Other Course').filter(has_text='CI Learner')
    row.get_by_role('button', name='پذیرش و ثبت‌نام').click()
    learner.goto(enrolment)
    expect(learner.get_by_role('link', name='ورود به دوره')).to_be_visible()
    print('PASS: new course access is approved in Moodle after an actual learner request.', flush=True)
