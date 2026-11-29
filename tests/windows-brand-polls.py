"""Exercise Seavan branding and per-session polls in the real Moodle browser UI."""
import json
import os
import sys
from urllib.parse import urlencode, urlsplit

from playwright.sync_api import expect, sync_playwright

with open(sys.argv[1]) as data:
    fixture = json.load(data)

base = 'http://127.0.0.1:8080'
settings = base + '/admin/settings.php?section=themesettingseavan'
video = base + '/local/seavanmedia/view.php?' + urlencode({
    'id': fixture['course'], 'file': fixture['webmkey'], 'native': 1,
})
question = 'جلسه چه‌قدر کاربردی بود؟'


def sign_in(page, user, password):
    page.goto(base + '/login/index.php')
    page.locator('#username').fill(user)
    page.locator('#password').fill(password)
    page.locator('#loginbtn').click()
    page.wait_for_url(lambda url: '/login/index.php' not in url)


def brand_colors(page):
    return page.evaluate("""() => {
        const css = getComputedStyle(document.documentElement);
        return ['--sa-brand', '--sa-accent'].map(name => {
            const color = css.getPropertyValue(name).trim().toLowerCase();
            return /^#[0-9a-f]{3}$/.test(color) ? '#' + [...color.slice(1)].map(ch => ch + ch).join('') : color;
        });
    }""")


def set_palette(page, name, colors=None):
    page.goto(settings)
    select = page.locator('select[name="s_theme_seavan_palette"]')
    select.select_option(name)
    if colors:
        for key, color in zip(('brandprimary', 'brandaccent'), colors):
            page.locator(f'input[name="s_theme_seavan_{key}"]').fill(color)
    with page.expect_navigation(wait_until='domcontentloaded'):
        select.evaluate('(field) => field.form.requestSubmit()')


with sync_playwright() as runner:
    browser = runner.chromium.launch()
    admin = browser.new_page()
    sign_in(admin, 'admin', os.environ['SEAVAN_TEST_PASSWORD'])
    admin.goto(base + '/admin/user.php')
    assert brand_colors(admin) == ['#173559', '#fcaf17']
    expect(admin.locator('.sa-user-overview')).to_contain_text('حساب فعال')
    expect(admin.get_by_role('row').filter(has_text='CI Learner')).to_be_visible()
    set_palette(admin, 'forest')
    admin.goto(base + '/user/profile.php')
    assert brand_colors(admin) == ['#155448', '#65dba7']
    expect(admin.get_by_role('link', name='ویرایش اطلاعات')).to_be_visible()
    set_palette(admin, 'custom', ['#2768aa', '#123'])
    admin.goto(base + '/user/profile.php')
    assert brand_colors(admin) == ['#2768aa', '#112233']
    set_palette(admin, 'seavan')
    admin.goto(base + '/user/profile.php')
    assert brand_colors(admin) == ['#173559', '#fcaf17']
    print('PASS: blue/gold default, administrator palette change, user list and profile.', flush=True)

    admin.goto(video)
    admin.get_by_role('link', name='نظرسنجی این جلسه').click()
    selection = admin.locator('#sa-poll-session option:checked')
    expect(selection).to_have_text('Chapter 1/02 - Browser.webm')
    for _ in range(2):
        admin.locator('#sa-poll-question').fill(question)
        admin.locator('#sa-poll-options').fill('کاربردی بود\nبه توضیح بیشتری نیاز دارم')
        admin.get_by_role('button', name='ساخت و اتصال نظرسنجی').click()
        expect(admin.get_by_text('نظرسنجی برای جلسه ثبت شد.')).to_be_visible()
    link = admin.get_by_role('link', name=question, exact=True)
    expect(link).to_have_count(1)
    choice = urlsplit(link.get_attribute('href'))
    admin.goto(base + '/course/view.php?' + urlencode({'id': fixture['course']}))
    section = admin.locator('.course-section').filter(has_text='Chapter 1').first
    expect(section.get_by_role('link', name=question, exact=False)).to_be_visible()

    student = browser.new_page()
    sign_in(student, 'ci-unstarted', 'Ci-Test-Only!2026')
    student.goto(video)
    expect(student.get_by_role('link', name='نظرسنجی این جلسه')).not_to_be_visible()
    poll = student.locator('[data-sa-checkpoints]').get_by_role('link', name=question, exact=True)
    expect(poll).not_to_be_visible()
    student.locator('#sam-player').dispatch_event('ended')
    expect(poll).to_be_visible()
    poll.click()
    student.get_by_role('radio', name='کاربردی بود', exact=True).check()
    student.locator('form:has(input[name="answer"]) input[type="submit"]').click()
    expect(student.locator('#region-main')).to_contain_text('کاربردی بود')

    admin.goto(base + '/mod/choice/report.php?' + choice.query)
    expect(admin.locator('#region-main')).to_contain_text('CI Unstarted')
    print('PASS: real Moodle Choice created once, shown after playback, answered and reported.', flush=True)
