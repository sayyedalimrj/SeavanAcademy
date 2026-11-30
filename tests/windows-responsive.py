"""Check the Academy's regular course, profile, calendar and inbox entry points."""
from datetime import datetime, timezone
import json
import os
import re
import sys
from urllib.parse import urlencode
from uuid import uuid4

from playwright.sync_api import TimeoutError, expect, sync_playwright

base = 'http://127.0.0.1:8080'
with open(sys.argv[1], encoding='ascii') as source:
    fixtures = json.load(source)
with open(sys.argv[2], encoding='ascii') as source:
    people = json.load(source)
course = str(fixtures['course'])
profile = '/user/profile.php'
inbox = '[data-region="message-index"]'
admin_password = os.environ['SEAVAN_TEST_PASSWORD']


def login(page, username, password):
    page.goto(base + '/login/index.php?lang=fa')
    page.locator('#username').fill(username)
    page.locator('#password').fill(password)
    page.locator('#loginbtn').click()
    page.wait_for_url(lambda url: '/login/index.php' not in url)


def check_width(page):
    try:
        page.wait_for_function("""() => {
            const page = document.scrollingElement;
            if (page.scrollWidth <= innerWidth + 1) return true;
            const original = page.scrollLeft;
            page.scrollLeft = -page.scrollWidth;
            const start = page.scrollLeft;
            page.scrollLeft = page.scrollWidth;
            const end = page.scrollLeft;
            page.scrollLeft = original;
            return Math.abs(end - start) <= 1;
        }""", timeout=8000)
    except TimeoutError:
        overflow = page.evaluate("""() => ({
            viewport: innerWidth,
            content: document.documentElement.scrollWidth,
            client: document.documentElement.clientWidth,
            elements: [...document.body.querySelectorAll('*')].filter(element => {
                const box = element.getBoundingClientRect();
                return box.width > 8 && (box.right > innerWidth + 2 || box.left < -2) &&
                    getComputedStyle(element).visibility === 'visible' &&
                    !element.closest('.reportbuilder-wrapper > .mt-2');
            }).slice(0, 20).map(element => [element.tagName, element.id, String(element.className)])
        })""")
        raise AssertionError(f'Horizontal page overflow at {page.url}: {overflow}') from None


with sync_playwright() as runner:
    browser = runner.chromium.launch(executable_path=os.getenv('SEAVAN_CHROMIUM_EXECUTABLE') or None)
    admin = browser.new_page(viewport={'width': 1280, 'height': 850})
    login(admin, 'admin', admin_password)
    admin.goto(base + '/course/index.php')
    card = admin.locator('.seavan-course').filter(has_text='CI Media Course')
    expect(card.locator('.sa-course-body a.btn')).to_have_count(1)
    enter = card.get_by_role('link', name='ورود به دوره', exact=True)
    expect(enter).to_have_attribute('href', re.compile(r'/course/view\.php\?id=' + course))
    admin.locator('[data-sa-theme-toggle]').click()
    expect(admin.locator('body')).to_have_class(re.compile(r'\bsa-dark\b'))
    expect(card.locator('h3 a')).to_have_css('color', 'rgb(245, 248, 255)')
    expect(card.locator('.sa-cover-category')).to_have_css('color', 'rgb(255, 255, 255)')
    enter.click()
    expect(admin.locator('.course-section').filter(has_text='Chapter 1').first).to_be_visible()
    drawer = admin.locator('#theme_boost-drawers-courseindex')
    if not drawer.is_visible():
        admin.locator('.drawer-left-toggle button').click()
    expect(drawer).to_be_visible()
    admin.wait_for_function("""() => {
        const rail = document.querySelector('.sa-rail').getBoundingClientRect();
        const drawer = document.querySelector('#theme_boost-drawers-courseindex').getBoundingClientRect();
        return drawer.right <= rail.left + 1 && rail.left - drawer.right < 3 && drawer.width > 140;
    }""")
    check_width(admin)
    print('PASS: one native course button, bright dark-mode titles and a separate course drawer.', flush=True)

    for width in (1600, 1160, 850, 540, 390, 320):
        admin.set_viewport_size({'width': width, 'height': 850})
        admin.goto(base + profile)
        expect(admin.locator('.profile_tree .node_category').first).to_be_visible()
        check_width(admin)
        assert admin.locator('#topofscroll').evaluate(
            """(el) => el.clientWidth / el.parentElement.clientWidth > .86"""
        ), width
        if width <= 540:
            assert len(admin.locator('.profile_tree').evaluate(
                "(el) => getComputedStyle(el).gridTemplateColumns.split(' ')"
            )) == 1, width
    video = '/local/seavanmedia/view.php?' + urlencode({'id': course, 'file': fixtures['webmkey']})
    admin.goto(base + video)
    player = admin.locator('.sam-player-wrap')
    play = player.locator('.vjs-big-play-button')
    expect(play).to_be_visible()
    video_box, play_box = player.bounding_box(), play.bounding_box()
    heading = admin.locator('.sam-lesson-heading').bounding_box()
    assert heading['y'] + heading['height'] <= video_box['y']
    assert video_box['x'] + 4 < play_box['x'] < video_box['x'] + video_box['width'] - play_box['width']
    play.click()
    expect(player.locator('video')).to_have_js_property('paused', False)
    check_width(admin)
    admin.goto(base + '/admin/user.php')
    expect(admin.get_by_role('row').filter(has_text='CI Learner')).to_be_visible()
    check_width(admin)
    assert admin.locator('.reportbuilder-wrapper > .mt-2').evaluate(
        '(el) => el.scrollWidth > el.clientWidth'
    )
    print('PASS: profile, video playback and the user-management table adapt to phone and desktop.', flush=True)

    known_day = int(datetime(2024, 3, 20, 12, tzinfo=timezone.utc).timestamp())
    admin.goto(base + f'/calendar/view.php?view=month&time={known_day}')
    calendar_page = admin.locator('#region-main')
    month = calendar_page.locator('.calendar-controls .current').first
    expect(month).to_contain_text('فروردین')
    expect(month).to_contain_text(re.compile(r'1403|۱۴۰۳'))
    calendar = calendar_page.locator('table.calendarmonth')
    expect(calendar.locator('thead th').first.locator('.sr-only')).to_have_text('شنبه')
    calendar_page.locator('.calendar-controls .next').first.click()
    expect(month).to_contain_text('اردیبهشت')
    check_width(admin)
    admin.set_viewport_size({'width': 1040, 'height': 800})
    calendar_page.locator('[data-action="new-event-button"]').first.click()
    dialog = admin.locator('[role="dialog"]:visible')
    title = 'رویداد آزمایشی شمسی ' + uuid4().hex[:8]
    dialog.locator('input[name="name"]').fill(title)
    for field, value in {'day': '3', 'month': '2', 'year': '1403'}.items():
        dialog.locator(f'[name="timestart[{field}]"]').select_option(value)
    dialog.locator('[data-action="save"]').click()
    expect(calendar.locator('td[data-day="3"]').get_by_text(title, exact=True).first).to_be_visible()
    print('PASS: Saturday-first Persian month navigation and saving a real Moodle event.', flush=True)

    learner = browser.new_page(viewport={'width': 390, 'height': 620})
    login(learner, 'ci-learner', 'Ci-Test-Only!2026')
    learner.goto(base + '/message/index.php')
    app = learner.locator(inbox)
    expect(app.locator('.conversationcontainer')).to_be_visible()
    app.locator('[data-region="view-overview-search-input"]').click()
    search = app.locator('[data-region="search-input"]:visible')
    expect(search).to_be_visible()
    search.fill('CI Unstarted')
    app.locator('[data-action="search"]:visible').click()
    result = app.locator('[data-region="view-search"]:visible').get_by_text('CI Unstarted', exact=True).first
    expect(result).to_be_visible()
    result.click()
    composer = app.locator('[data-region="send-message-txt"]:visible')
    received = 'آزمایش نمایش پیام ' + uuid4().hex[:8]
    composer.fill(received)
    app.locator('[data-action="send-message"]:visible').click()
    expect(app.locator('[data-region="message"]').filter(has_text=received)).to_be_visible()
    expect(app.locator('.conversationcontainer')).to_be_hidden()
    app.get_by_role('button', name='بازگشت به گفت‌وگوها').click()
    expect(app.locator('.conversationcontainer')).to_be_visible()
    check_width(learner)
    recipient = browser.new_page(viewport={'width': 390, 'height': 620})
    login(recipient, 'ci-unstarted', 'Ci-Test-Only!2026')
    recipient.goto(base + f'/message/index.php?id={people["learner"]}')
    expect(recipient.locator(inbox + ' [data-region="message"]').filter(has_text=received)).to_be_visible()
    recipient.locator(inbox).get_by_role('button', name='بازگشت به گفت‌وگوها').click()
    expect(recipient.locator(inbox + ' .conversationcontainer')).to_be_visible()
    print('PASS: mobile contact search, real sending and recipient history, and return to the list.', flush=True)
