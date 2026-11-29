"""Verify the approval workflow against signed playback and real Moodle downloads."""
import json
import os
import sys
from urllib.parse import urlencode, urlsplit
from zipfile import ZipFile

from playwright.sync_api import expect, sync_playwright

with open(sys.argv[1]) as data:
    fixture = json.load(data)
base = 'http://127.0.0.1:8080'
media = base + '/local/seavanmedia'
course = fixture['course']
other = fixture['other']
individual = media + '/file.php?' + urlencode({'id': course, 'file': fixture['webmkey'], 'download': 1})
center = media + '/downloads.php?' + urlencode({'id': course})
review = media + '/downloadrequests.php'


def sign_in(page, user, password):
    page.goto(base + '/login/index.php')
    page.locator('#username').fill(user)
    page.locator('#password').fill(password)
    page.locator('#loginbtn').click()
    page.wait_for_url(lambda url: '/login/index.php' not in url, wait_until='domcontentloaded')


def download(page, locator):
    with page.expect_download(timeout=30000) as saved:
        locator.click()
    return saved.value


def archive_entries(page, locator):
    saved = download(page, locator)
    assert saved.suggested_filename.endswith('.zip')
    with ZipFile(saved.path()) as archive:
        assert archive.testzip() is None
        return set(archive.namelist())


def denied(page, url):
    response = page.request.get(url, max_redirects=0)
    assert 'attachment' not in response.headers.get('content-disposition', ''), response.status
    assert response.status != 206


with sync_playwright() as test:
    browser = test.chromium.launch()
    learner = browser.new_page(viewport={'width': 1400, 'height': 900})
    manager = browser.new_page()
    bystander = browser.new_page()
    sign_in(learner, 'ci-learner', 'Ci-Test-Only!2026')
    sign_in(manager, 'admin', os.environ['SEAVAN_TEST_PASSWORD'])
    sign_in(bystander, 'ci-unstarted', 'Ci-Test-Only!2026')

    denied(learner, individual)
    learner.goto(media + '/view.php?' + urlencode({'id': course, 'file': fixture['webmkey'], 'native': 1}))
    learner.get_by_role('link', name='درخواست دسترسی دانلود').click()
    expect(learner).to_have_url(center)
    learner.locator('#sa-download-note').fill('CI approval test')
    learner.get_by_role('button', name='ارسال درخواست دانلود').click()
    expect(learner.locator('.sa-dl-badge')).to_have_text('در انتظار بررسی')
    denied(learner, individual)

    manager.goto(review)
    pending = manager.locator('[data-download-request=pending]').filter(has_text='CI Learner')
    expect(pending).to_contain_text('CI approval test')
    pending.get_by_role('button', name='تأیید دانلود').click()
    expect(pending).to_have_count(0)
    learner.reload()
    expect(learner.get_by_role('link', name='دانلود کل دوره (ZIP)', exact=True)).to_be_visible()

    webm = 'Chapter 1/02 - Browser.webm'
    mp4 = 'Chapter 1/01 - Sample.mp4'
    browser_link = learner.get_by_role('link', name='دانلود 02 - Browser.webm', exact=True)
    authorized_url = browser_link.get_attribute('href')
    assert authorized_url
    downloaded = download(learner, browser_link)
    assert downloaded.suggested_filename == '02 - Browser.webm'
    assert downloaded.path().read_bytes().startswith(bytes.fromhex('1a45dfa3'))

    byte_range = learner.request.get(authorized_url, headers={'Range': 'bytes=0-15'})
    assert byte_range.status == 206 and byte_range.body() == downloaded.path().read_bytes()[:16], byte_range.status
    denied(bystander, authorized_url)
    denied(manager, authorized_url)
    denied(learner, media + '/file.php?' + urlencode({'id': other, 'file': fixture['otherkey'], 'download': 1}))
    print('PASS: manager approval is private to one enrolled learner and one Moodle course, including ranged file downloads.', flush=True)

    assert archive_entries(learner, learner.get_by_role('link', name='دانلود کل دوره (ZIP)', exact=True)) == {webm, mp4}
    assert archive_entries(learner, learner.get_by_role('link', name='دانلود پوشه (ZIP)', exact=True)) == {webm, mp4}

    selected = learner.get_by_role('button', name='ZIP فایل‌های منتخب')
    expect(selected).to_be_disabled()
    learner.get_by_role('button', name='انتخاب فایل‌های این بخش').click()
    expect(learner.locator('input[name="files[]"]:checked')).to_have_count(2)
    learner.get_by_role('button', name='پاک‌کردن انتخاب').click()
    expect(selected).to_be_disabled()
    learner.get_by_role('checkbox', name='02 - Browser.webm').check()
    assert archive_entries(learner, selected) == {webm}
    learner.get_by_role('button', name='تقسیم فایل‌های منتخب').click()
    assert archive_entries(learner, learner.get_by_role('button', name='دریافت بخش 1')) == {webm}
    learner.goto(center)
    learner.get_by_role('link', name='دانلود چندبخشی', exact=True).click()
    part = learner.get_by_role('link', name='دریافت بخش 1', exact=True)
    part_url = part.get_attribute('href')
    assert archive_entries(learner, part) == {webm, mp4}
    print('PASS: real ZIP contents for course, folder, selected files and separate parts.', flush=True)

    manager.goto(review + '?filter=approved')
    manager.locator('[data-download-request=approved]').filter(has_text='CI Learner').get_by_role('button', name='لغو دسترسی').click()
    learner.goto(center)
    expect(learner.locator('.sa-dl-badge')).to_have_text('لغو شده')
    denied(learner, authorized_url)
    denied(learner, part_url)
    print('PASS: revocation blocks already-issued direct and archive URLs.', flush=True)
