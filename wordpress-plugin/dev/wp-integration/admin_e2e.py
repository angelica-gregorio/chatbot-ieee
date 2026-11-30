import os
import time
from playwright.sync_api import sync_playwright, expect
S = os.environ["WP_TEST_DIR"]
HERE = os.path.dirname(os.path.abspath(__file__))
WP, SVC = "http://127.0.0.1:8090", "http://127.0.0.1:8000"
CERT = "Will I get a certificate for attending an event?"
results = []
def check(name, fn):
    try:
        results.append((name, True, fn() or ""))
    except Exception as e:
        results.append((name, False, str(e).splitlines()[0][:200]))
with sync_playwright() as p:
    b = p.chromium.launch()
    ctx = b.new_context(viewport={"width": 1280, "height": 900})
    page = ctx.new_page()
    errors = []
    page.on("pageerror", lambda e: errors.append(str(e)))

    def log_row(text):
        """The log row whose question contains text (not the FAQ titles in its picker)."""
        return page.locator("table.wp-list-table tbody tr").filter(has=page.locator(".column-question", has_text=text))

    def add(row):
        """Click the row's Add button and wait for the log screen to come back."""
        with page.expect_navigation():
            row.get_by_role("button", name="Add", exact=True).click()

    def widget_on_wp():
        page.goto(WP + "/")
        page.locator(".org-chatbot__launcher").click()
        page.locator("#org-chatbot-input").fill("Where is the sign-up form for events?")
        page.keyboard.press("Enter")
        expect(page.locator(".org-chatbot__msg--bot:not(.is-pending)").nth(1)).to_contain_text("registration form on that page")
        page.screenshot(path=f"{S}/wp-front.png")
    check("Widget on the real WordPress front page answers (CORS ok)", widget_on_wp)

    def login():
        page.goto(WP + "/wp-login.php")
        page.fill("#user_login", "admin"); page.fill("#user_pass", "local-test-pass-123")
        page.click("#wp-submit"); page.wait_for_url("**/wp-admin/**")
    check("Admin login", login)

    def log_screen():
        page.goto(WP + "/wp-admin/admin.php?page=org-chatbot")
        expect(page.locator("h1")).to_have_text("Unanswered questions")
        rows = page.locator("table.wp-list-table tbody tr")
        expect(rows).to_have_count(6)
        expect(page.locator("table.wp-list-table")).to_contain_text("[name]")
        page.screenshot(path=f"{S}/wp-log.png", full_page=True)
        return f"{rows.count()} rows"
    check("Unanswered log screen lists redacted questions", log_screen)

    def add_to_faq():
        row = log_row("Is there proof of attendance?")
        select = row.locator("select[name^='org_chatbot_faq']")
        picked = select.input_value()
        assert select.evaluate("s => s.selectedOptions[0].text") == CERT, picked
        expect(row).to_contain_text("Closest match the chatbot found")
        add(row)
        expect(page.locator(".org-chatbot-notice.notice-success")).to_contain_text(f'Added to "{CERT}"')
        expect(page.locator("table.wp-list-table tbody tr")).to_have_count(5)
        page.screenshot(path=f"{S}/wp-log-added.png", full_page=True)
        # WordPress tells the service to reload, so the same wording is answered from now on.
        deadline, reply = time.time() + 15, {}
        while time.time() < deadline:
            reply = page.request.post(SVC + "/v1/chat", data={"message": "Is there proof of attendance?"}).json()
            if reply.get("type") == "answer":
                break
            time.sleep(0.5)
        assert reply.get("type") == "answer" and reply.get("faq_id") == picked, reply
        return f"answered from FAQ {picked}"
    check("'Add to FAQ' preselects the closest match; Add makes the bot answer it", add_to_faq)

    def add_needs_a_pick():
        row = log_row("is there a dress code")
        assert row.locator("select[name^='org_chatbot_faq']").input_value() == "0"  # no closest match
        add(row)
        expect(page.locator(".org-chatbot-notice.notice-warning")).to_contain_text("Choose an FAQ entry first")
        expect(page.locator("table.wp-list-table tbody tr")).to_have_count(5)
    check("'Add to FAQ' without a chosen entry changes nothing", add_needs_a_pick)

    def add_from_stale_page():
        # On an old page the row id may now hold another question: nothing may be added or removed.
        row = log_row("is there a dress code")
        row.locator("select[name^='org_chatbot_faq']").select_option(label=CERT)
        row.get_by_role("button", name="Add", exact=True).evaluate("b => { b.value = '0'.repeat(40); }")
        add(row)
        expect(page.locator(".org-chatbot-notice.notice-warning")).to_contain_text("no longer in the log")
        expect(page.locator("table.wp-list-table tbody tr")).to_have_count(5)
        page.reload()
        expect(page.locator(".org-chatbot-notice")).to_have_count(0)
        row = log_row("is there a dress code")
        row.hover()  # row actions show on hover
        delete = row.locator("button[name='org_chatbot_delete']")
        delete.evaluate("b => { b.value = '0'.repeat(40); }")
        with page.expect_navigation():
            delete.click()
        expect(page.locator("table.wp-list-table tbody tr")).to_have_count(5)
    check("Add and Delete from a stale page change nothing; the notice is not repeated", add_from_stale_page)

    def add_existing_wording():
        # Logged again before the reload, in other punctuation and case: must not be added twice.
        page.request.post(WP + "/wp-json/org-chatbot/v1/unanswered", data={"question": "is there proof of attendance"}, headers={"X-Org-Chatbot-Key": "test-secret"})
        page.goto(WP + "/wp-admin/admin.php?page=org-chatbot")
        row = log_row("is there proof of attendance")
        row.locator("select[name^='org_chatbot_faq']").select_option(label=CERT)
        add(row)
        expect(page.locator(".org-chatbot-notice.notice-success")).to_contain_text("already has this wording")
        expect(page.locator("table.wp-list-table tbody tr")).to_have_count(5)
        page.locator(".org-chatbot-notice.notice-success").get_by_role("link", name="Edit the FAQ entry").click()
        alts = page.locator("textarea[name='org_chatbot_alt_questions']")
        expect(alts).to_be_attached(timeout=15000)
        lines = [line for line in alts.input_value().splitlines() if "proof of attendance" in line.lower()]
        assert lines == ["Is there proof of attendance?"], lines
        page.goto(WP + "/wp-admin/admin.php?page=org-chatbot")
    check("'Add to FAQ' skips a wording the entry already has", add_existing_wording)

    def create_faq_prefill():
        link = log_row("secret handshake").get_by_role("link", name="Create FAQ entry")
        href = link.get_attribute("href")
        page.goto(WP + "/wp-admin/" + href.split("/wp-admin/")[-1] if "/wp-admin/" in href else href)
        page.wait_for_timeout(4000)
        title = page.evaluate("() => (window.wp && wp.data) ? wp.data.select('core/editor').getEditedPostAttribute('title') : document.title")
        assert "secret handshake" in title, title
        return title
    check("'Create FAQ entry' pre-fills the question as the title", create_faq_prefill)

    def chatbot_box():
        expect(page.locator("#org-chatbot")).to_be_attached(timeout=15000)
        assert page.locator("textarea[name='org_chatbot_alt_questions']").count() == 1
    check("FAQ editor shows the Chatbot box", chatbot_box)

    def delete_row():
        page.goto(WP + "/wp-admin/admin.php?page=org-chatbot")
        row = log_row("secret handshake")
        row.hover()  # row actions show on hover
        row.locator("button[name='org_chatbot_delete']").click()
        page.wait_for_url("**page=org-chatbot**")
        expect(page.locator("table.wp-list-table tbody tr")).to_have_count(4)
    check("Row delete works (nonce-protected POST)", delete_row)

    def bulk_delete():
        page.locator("table.wp-list-table tbody tr").first.locator("input[name='questions[]']").check()
        page.select_option("#org-chatbot-bulk", "delete")
        page.get_by_role("button", name="Apply").click()
        page.wait_for_url("**page=org-chatbot**")
        expect(page.locator("table.wp-list-table tbody tr")).to_have_count(3)
    check("Bulk delete works (no clash with admin-post action)", bulk_delete)

    def editor_cannot_add():
        ectx = b.new_context()
        ep = ectx.new_page()
        ep.goto(WP + "/wp-login.php")
        ep.fill("#user_login", "editor"); ep.fill("#user_pass", "local-test-pass-456")
        ep.click("#wp-submit"); ep.wait_for_url("**/wp-admin/**")
        assert ep.locator("#adminmenu").get_by_text("Unanswered questions").count() == 0
        ep.goto(WP + "/wp-admin/admin.php?page=org-chatbot")
        expect(ep.locator("body")).to_contain_text("not allowed")
        form = {"action": "org_chatbot_log", "org_chatbot_approve": "1", "org_chatbot_faq[1]": "1"}
        body = ectx.request.post(WP + "/wp-admin/admin-post.php", form=form).text()
        ectx.close()
        assert "not allowed" in body, body[:200]
    check("Editors see no log screen and cannot use 'Add to FAQ'", editor_cannot_add)

    def settings_screen():
        page.goto(WP + "/wp-admin/admin.php?page=org-chatbot-settings")
        expect(page.locator(".notice")).to_contain_text("Service connected: 12 FAQ entries loaded, lexical matcher")
        expect(page.locator("text=Set by ORG_CHATBOT_SHARED_SECRET in wp-config.php.")).to_be_visible()
        page.screenshot(path=f"{S}/wp-settings.png", full_page=True)
    check("Settings screen shows live service status", settings_screen)

    def settings_save():
        page.fill("input[name='org_chatbot_settings[concerns][4][keywords]'], textarea[name='org_chatbot_settings[concerns][4][keywords]']", "media, press, journalist, interview, photographer")
        page.fill("#ocb-service", "http://chatbot.example.org")
        page.locator("#submit").click()
        page.wait_for_load_state()
        expect(page.locator("#setting-error-service_url")).to_be_visible()
        page.fill("#ocb-service", "http://127.0.0.1:8000")
        page.locator("#submit").click()
        page.wait_for_load_state()
        expect(page.locator("textarea[name='org_chatbot_settings[concerns][4][keywords]']")).to_have_value("media, press, journalist, interview, photographer")
        expect(page.locator("textarea[name='org_chatbot_settings[concerns][1][links]']")).to_have_value("Events | https://example.org/events/")
    check("Settings form saves; plain-http public URL rejected; links survive", settings_save)

    results.append(("No JavaScript errors", not errors, "; ".join(errors)[:200]))
    b.close()
for n, ok, d in results:
    print(("PASS " if ok else "FAIL ") + n + (f"  [{d}]" if d else ""))
raise SystemExit(0 if all(ok for _, ok, _ in results) else 1)
