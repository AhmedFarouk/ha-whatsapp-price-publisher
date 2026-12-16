"""Run local HTML fixtures with real Chromium; never connect to WhatsApp."""
import os
from pathlib import Path
from playwright.sync_api import sync_playwright
root = Path(__file__).resolve().parent.parent
source = (root / 'extension/whatsapp.js').read_text(encoding='utf-8')
with sync_playwright() as p:
    options = {'headless': True, 'args': ['--no-sandbox']}
    if os.getenv('CHROMIUM_PATH'):
        options['executable_path'] = os.environ['CHROMIUM_PATH']
    browser = p.chromium.launch(**options)
    try:
        for fixture in ['dom-fixture.html', 'publication-dom-fixture.html']:
            page = browser.new_page()
            page.route('**/*', lambda route: route.abort())
            errors = []
            page.on('pageerror', lambda error: errors.append(str(error)))
            html = (root / 'tests' / fixture).read_text(encoding='utf-8').replace('<script src="../extension/whatsapp.js"></script>', '<script>'+source+'</script>')
            page.set_content(html)
            page.wait_for_function("!document.querySelector('#results').textContent.includes('RUNNING')", timeout=60000)
            result = page.locator('#results').inner_text()
            print(f'=== {fixture} ===\n{result}')
            if not result.endswith('ALL PASS') or errors:
                raise RuntimeError(f'{fixture}: {errors}')
            page.close()
    finally:
        browser.close()
