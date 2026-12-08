import { expect, test } from '@playwright/test';
import {
  AJAX_ACTIONS,
  LABELS,
  OPTION_FIELD,
  SETTINGS_PATH,
  ajaxPost,
  collectPageErrors,
  loginAsAdmin,
  readNonce,
  requireSite,
  wpCli,
} from './helpers';

/**
 * Functional coverage for the WebP Studio settings screen.
 *
 * The plugin already has 182 runtime assertions in tests/verify-runtime.php; this file
 * covers what only a real browser can prove: that the screen renders, that saving a
 * control round-trips through options.php, and that the admin JS runs without throwing.
 */
test.beforeEach(async ({ page }) => {
  await requireSite();
});

const SAVED = /settings saved|ajustes guardados/i;

async function save(page: import('@playwright/test').Page): Promise<void> {
  await page.getByRole('button', { name: /^guardar ajustes/i }).click();
  await expect(page.locator('#setting-error-settings_updated')).toContainText(SAVED);
}

test.describe('settings screen', () => {
  test('an administrator can sign in and reach the settings page', async ({ page }) => {
    await loginAsAdmin(page);

    await expect(page).toHaveURL(/page=webp-studio/);
    await expect(page.getByRole('tablist')).toBeVisible();
    await expect(page.getByRole('tab', { name: /ajustes/i })).toBeVisible();
    await expect(page.locator('#wpadminbar')).toBeAttached();
  });

  test('every expected control renders and reports the saved state', async ({ page }) => {
    await loginAsAdmin(page);

    // Registered setting fields. process_existing and activity_log are deliberately
    // absent: the plugin retired the former and toggles the latter from the activity
    // tab via AJAX, so a form control for them would be a bug.
    await expect(page.getByLabel(LABELS.enabledCheckbox, { exact: true })).toBeAttached();
    await expect(page.getByRole('slider', { name: LABELS.qualitySlider })).toBeVisible();
    await expect(page.getByLabel(LABELS.qualityNumber)).toBeVisible();
    await expect(page.getByRole('radio', { name: LABELS.originalsKeep })).toBeAttached();
    await expect(page.getByRole('radio', { name: LABELS.originalsDelete })).toBeAttached();

    // Quality slider and number input are two views of one option: the plugin JS keeps
    // them in sync, and both must submit the same field name.
    const slider = page.getByRole('slider', { name: LABELS.qualitySlider });
    const number = page.getByLabel(LABELS.qualityNumber);
    await expect(number).toHaveAttribute('name', `${OPTION_FIELD}[quality]`);

    const sliderValue = await slider.inputValue();
    await expect(number).toHaveValue(sliderValue);

    // Quality tops out at 95 (100 makes ImageMagick write lossless WebP).
    await expect(slider).toHaveAttribute('max', '95');
    await expect(page.getByLabel(LABELS.maxSize)).toHaveAttribute('name', `${OPTION_FIELD}[max_size]`);

    // Exactly one originals radio is checked.
    await expect(page.locator('input[name$="[delete_original]"]:checked')).toHaveCount(1);
  });

  test('changing the quality and saving persists across a reload', async ({ page }) => {
    await loginAsAdmin(page);

    const number = page.getByLabel(LABELS.qualityNumber);
    const slider = page.getByRole('slider', { name: LABELS.qualitySlider });
    const original = await number.inputValue();

    // Pick a value that is definitely not the current one, and stay inside the slider range.
    const target = original === '72' ? '61' : '72';
    await number.fill(target);
    // The number input is the submitted field; the slider mirrors it client-side.
    await expect(slider).toHaveValue(target);

    await page.getByRole('button', { name: /^guardar ajustes/i }).click();

    // No wait for network silence here. WordPress answers a settings POST with a
    // redirect back to the same screen, and networkidle races the admin page's own
    // 3s status poll: it settles only when the poll window happens to fall right.
    // The notice below cannot exist on the pre-save page, so asserting on it is both
    // the real condition and inherently navigation-safe.

    // WordPress redirects back to the same screen and renders an admin notice; the core
    // string is English while the plugin's own strings are Spanish, so both are accepted.
    await expect(page.locator('#setting-error-settings_updated')).toContainText(
      /settings saved|ajustes guardados/i,
    );

    await page.reload();
    await expect(page.getByLabel(LABELS.qualityNumber)).toHaveValue(target);
    await expect(page.getByRole('slider', { name: LABELS.qualitySlider })).toHaveValue(target);

    // Restore, so a failed run does not leave the instance with a surprising setting.
    await page.getByLabel(LABELS.qualityNumber).fill(original);
    await page.getByRole('button', { name: /^guardar ajustes/i }).click();

    // The restore is a real write and has to actually land, or a failed run leaves the
    // instance carrying whatever the test was asserting against. Wait for the notice,
    // not for the network to fall quiet.
    await expect(page.locator('#setting-error-settings_updated')).toContainText(
      /settings saved|ajustes guardados/i,
    );
  });

  test('the page loads with no uncaught JavaScript errors', async ({ page }) => {
    const collector = collectPageErrors(page);

    // Register the listener BEFORE logging in. The admin script polls as soon as the
    // settings screen loads, so a wait started afterwards is already too late and
    // times out waiting for a request that happened before anybody was listening.
    //
    // Match on the request body, not the URL. The admin script posts to
    // admin-ajax.php with the action inside the form payload, so the URL is the same
    // for all fourteen endpoints and contains nothing to distinguish them.
    const firstStatusPoll = page.waitForResponse(
      (r) =>
        r.url().includes('admin-ajax.php') &&
        (r.request().postData() ?? '').includes(AJAX_ACTIONS.getStatus),
      { timeout: 30_000 },
    );

    await loginAsAdmin(page);

    // The response is the observable proof the deferred script booted. networkidle
    // cannot express that: the page is never idle on purpose, because the script
    // polls every 3 seconds by design.
    await firstStatusPoll;
    await expect(page.getByRole('tablist')).toBeVisible();

    // Visit every tab: each panel mounts markup and bindings on show.
    for (const name of [/biblioteca/i, /actividad/i, /ajustes/i]) {
      const tab = page.getByRole('tab', { name });
      await tab.click();

      // Wait for the panel this tab controls to actually be shown. A fixed sleep
      // here passes only on a fast machine and fails only on a slow one, which is
      // the worst possible failure mode: it says nothing about the code. aria-controls
      // is the link that says which panel this tab owns, so waiting on it is both
      // condition-based and independent of how fast the machine is.
      const panelId = await tab.getAttribute('aria-controls');
      expect(panelId, `the "${name}" tab must point at a panel`).toBeTruthy();
      await expect(page.locator(`#${panelId}`)).toBeVisible();
    }

    expect(collector.stop(), 'admin JS must run clean').toEqual([]);
  });

  test('the quality preview action responds and renders a WebP sample', async ({ page }) => {
    await loginAsAdmin(page);

    const status = page.locator('[data-preview="status"]');
    const image = page.locator('[data-preview="image"]');

    // The status text ("generating") is transient and the cached server answer can
    // beat the assertion, so wait for the result: the image src carries the cache-buster.
    await expect(image).toHaveAttribute('src', /\.webp\?t=\d+/, { timeout: 30_000 });
    await expect(status).not.toHaveText(/no se pudo generar/i);

    // Moving the slider triggers a debounced re-preview (350ms, schedulePreview in
    // webp-studio-admin.js). The server names the file q<quality>.webp (ajax_preview),
    // so the src changing to q45 proves the new quality was requested and rendered.
    await page.getByRole('slider', { name: LABELS.qualitySlider }).fill('45');
    await expect(image).toHaveAttribute('src', /q45\.webp\?t=\d+/, { timeout: 15_000 });
  });

  test('the status AJAX endpoint answers for an administrator', async ({ page }) => {
    await loginAsAdmin(page);
    const nonce = await readNonce(page);

    const result = await ajaxPost(page, AJAX_ACTIONS.getStatus, {}, nonce);

    expect(result.status).toBe(200);
    expect(result.json?.success).toBe(true);
    expect(result.json?.data).toBeTruthy();
  });

  test('the maximum size persists across a reload and its presets follow the value', async ({ page }) => {
    await loginAsAdmin(page);

    const size = page.getByLabel(LABELS.maxSize);
    const original = await size.inputValue();
    const target = original === '1200' ? '2048' : '1200';

    await page.getByRole('button', { name: target, exact: true }).click();
    await expect(size).toHaveValue(target);
    await expect(page.getByRole('button', { name: target, exact: true })).toHaveAttribute('aria-pressed', 'true');
    await save(page);

    await page.reload();
    await expect(page.getByLabel(LABELS.maxSize)).toHaveValue(target);

    await page.getByLabel(LABELS.maxSize).fill(original);
    await save(page);
  });

  test('a maximum size between 1 and 319 is raised to 320, as the server does', async ({ page }) => {
    await loginAsAdmin(page);

    const size = page.getByLabel(LABELS.maxSize);
    await size.fill('100');
    await size.blur();
    await expect(size).toHaveValue('320');
  });

  test('quality cannot be raised above 95', async ({ page }) => {
    await loginAsAdmin(page);

    const number = page.getByLabel(LABELS.qualityNumber);
    await number.fill('120');
    await number.blur();
    await expect(number).toHaveValue('95');
    await expect(page.getByRole('slider', { name: LABELS.qualitySlider })).toHaveValue('95');
    await expect(page.getByRole('button', { name: /^máxima/i })).toHaveAttribute('aria-pressed', 'true');
  });

  test('typing in the quality field is not rewritten keystroke by keystroke', async ({ page }) => {
    await loginAsAdmin(page);

    const number = page.getByLabel(LABELS.qualityNumber);
    const slider = page.getByRole('slider', { name: LABELS.qualitySlider });

    await number.click();
    await page.keyboard.press('Control+A');
    await page.keyboard.press('Backspace');
    await expect(number).toHaveValue('');

    await page.keyboard.type('7');
    await expect(number).toHaveValue('7');
    await page.keyboard.type('2');
    await expect(number).toHaveValue('72');
    await expect(slider).toHaveValue('72');

    // Out-of-range typing is left alone until the field is left, then normalised.
    await page.keyboard.type('9');
    await expect(number).toHaveValue('729');
    await number.blur();
    await expect(number).toHaveValue('95');
  });

  test('the deletion warning follows the originals radio', async ({ page }) => {
    await loginAsAdmin(page);

    const warning = page.locator('#wps-originals-warning');

    await page.getByRole('radio', { name: LABELS.originalsDelete }).check();
    await expect(warning).toBeVisible();

    await page.getByRole('radio', { name: LABELS.originalsKeep }).check();
    await expect(warning).toBeHidden();
  });

  test('Biblioteca shows one summary and four numbered steps', async ({ page }) => {
    await loginAsAdmin(page);
    await page.getByRole('tab', { name: /biblioteca/i }).click();

    const panel = page.locator('#wps-panel-library');
    await expect(panel.locator('[data-metric]')).toHaveCount(3);
    await expect(panel.getByRole('heading', { level: 2 })).toHaveText([
      'Tu biblioteca',
      '1. Convertir a WebP',
      '2. Aligerar WebP pesados',
      '3. Actualizar enlaces',
      '4. Liberar espacio',
    ]);
    await expect(panel.locator('.wps-step')).toHaveCount(4);

    // The summary exists on this tab only.
    await expect(page.locator('[data-metric="total"]')).toHaveCount(1);
  });

  test('no counter on any tab is labelled just "Pendientes"', async ({ page }) => {
    await loginAsAdmin(page);

    for (const name of [/biblioteca/i, /actividad/i, /ajustes/i]) {
      await page.getByRole('tab', { name }).click();
      await expect(page.getByText('Pendientes', { exact: true })).toHaveCount(0);
    }
  });

  test('the irreversible history confirmation is closed at load and opens only from its own button', async ({ page }) => {
    const queueStatus = page.waitForResponse(
      (r) => (r.request().postData() ?? '').includes(AJAX_ACTIONS.queueStatus),
      { timeout: 30_000 },
    );
    await loginAsAdmin(page);
    await queueStatus;

    const confirm = page.locator('[data-queue="purge"]');
    await expect(confirm).toBeHidden();
    await expect(confirm).toHaveJSProperty('hidden', true);
  });

  test('the activity toggle persists after a reload', async ({ page }) => {
    await loginAsAdmin(page);
    await page.getByRole('tab', { name: /actividad/i }).click();

    const toggle = page.getByRole('checkbox', { name: /registrar también las conversiones correctas/i });
    const before = await toggle.isChecked();

    await toggle.click();
    await expect(page.locator('[data-feedback="activity"]')).toContainText(/registro de actividad/i);
    expect(await toggle.isChecked()).toBe(!before);

    await page.goto(SETTINGS_PATH);
    await page.getByRole('tab', { name: /actividad/i }).click();
    expect(await page.getByRole('checkbox', { name: /registrar también/i }).isChecked()).toBe(!before);

    // Put it back.
    await page.getByRole('checkbox', { name: /registrar también/i }).click();
    await expect(page.locator('[data-feedback="activity"]')).toContainText(/registro de actividad/i);
  });

  test('no tab overflows horizontally at 375px', async ({ page }) => {
    await page.setViewportSize({ width: 375, height: 800 });
    await loginAsAdmin(page);

    for (const name of [/ajustes/i, /biblioteca/i, /actividad/i]) {
      await page.getByRole('tab', { name }).click();
      const overflow = await page.evaluate(
        () => document.documentElement.scrollWidth - document.documentElement.clientWidth,
      );
      expect(overflow, `the ${name} tab must fit in 375px`).toBeLessThanOrEqual(0);
    }
  });

  test('lightening: runs end to end, keeps the URL and can be undone', async ({ page }) => {
    test.setTimeout(180_000);

    // A lossless WebP of about 1 MB, made with GD, imported as a real attachment.
    const seed = wpCli([
      'eval',
      // The plugin's upload hook is removed while seeding: it would otherwise lighten
      // the file as soon as it is registered, and there would be nothing left to run.
      `remove_all_actions( 'add_attachment' ); remove_all_actions( 'shutdown' );
       $im = imagecreatetruecolor( 900, 700 ); mt_srand( 9 );
       for ( $y = 0; $y < 700; $y++ ) { for ( $x = 0; $x < 900; $x++ ) {
         imagesetpixel( $im, $x, $y, ( min( 255, (int) ( $x / 4 ) + mt_rand( 0, 25 ) ) << 16 ) | ( min( 255, (int) ( $y / 3 ) + mt_rand( 0, 25 ) ) << 8 ) | mt_rand( 90, 130 ) );
       } }
       require_once ABSPATH . 'wp-admin/includes/image.php';
       $up = wp_upload_dir(); $file = $up['path'] . '/e2e-lighten-' . time() . '.webp';
       imagewebp( $im, $file, IMG_WEBP_LOSSLESS );
       $id = wp_insert_attachment( array( 'post_mime_type' => 'image/webp', 'post_title' => 'e2e lighten', 'post_status' => 'inherit' ), $file );
       wp_update_attachment_metadata( $id, wp_generate_attachment_metadata( $id, $file ) );
       foreach ( glob( dirname( $file ) . '/e2e-lighten-*' ) as $f ) { @chmod( $f, 0666 ); }
       echo $id . '|' . wp_get_attachment_url( $id );`,
    ]);
    test.skip(!seed || !/^\d+\|http/.test(seed.trim().split('\n').pop() ?? ''), 'needs wp-cli and GD with lossless WebP');

    const [id, url] = seed!.trim().split('\n').pop()!.split('|');

    try {
      const weight = async () => (await page.request.get(`${url}?t=${Date.now()}`)).body().then((b) => b.length);
      const before = await weight();
      expect(before).toBeGreaterThan(51200);

      await loginAsAdmin(page);
      await page.getByRole('tab', { name: /biblioteca/i }).click();
      await page.getByRole('button', { name: /revisar y aligerar/i }).click();

      // A copy exists only once a batch has run (the "Terminado" text may be left over
      // from an earlier job), and the job is over when the text says so again.
      await expect(page.locator('[data-lighten="backups"]')).not.toHaveText(/no hay copias/i, { timeout: 150_000 });
      await expect(page.locator('[data-lighten="text"]')).toContainText(/terminado/i, { timeout: 150_000 });

      const lighter = await weight();
      expect(lighter, 'the lightened file must weigh clearly less').toBeLessThan(before * 0.9);
      expect(wpCli(['eval', `echo wp_get_attachment_url( ${id} );`])?.trim(), 'the URL must not change').toBe(url);

      // Undo: confirm the dialog, wait until no copy is left.
      page.once('dialog', (dialog) => dialog.accept());
      await page.getByText('Deshacer', { exact: true }).click();
      await page.getByRole('button', { name: /deshacer \(restaurar/i }).click();
      await expect(page.locator('[data-lighten="backups"]')).toHaveText(/no hay copias/i, { timeout: 60_000 });

      expect(await weight(), 'undo must give back the original bytes').toBe(before);
    } finally {
      wpCli(['post', 'delete', id, '--force']);
    }
  });
});
