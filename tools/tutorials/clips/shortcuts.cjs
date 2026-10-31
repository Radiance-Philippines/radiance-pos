// Mga shortcut sa keyboard: the register's keys (Alt + 1 to Alt + 9, Esc), a whole sale without the mouse (#151:
// owner, 2026-10-28: "is the cashier keyboard shortcuts where discussed in the tutorial???"; Taglish or English)
module.exports = {
    lead: { tl: 'Isang buong benta gamit lang ang keyboard: Alt + 1 hanggang Alt + 9.', en: 'A whole sale with the keyboard only: Alt + 1 to Alt + 9.' },
    async run(t) {
        const l = t.l;
        await t.reset();
        await t.go('sales');
        await t.title(l('Mga shortcut sa keyboard', 'Keyboard shortcuts'), l('Kahera · mas mabilis, walang mouse', 'Register · faster, no mouse'));
        await t.say(l('Mas mabilis ang Kahera sa keyboard. Pindutin ang <b>Shortcuts</b>, o <b>Alt + 9</b>, para makita ang lahat.', 'The register is faster with the keyboard. Press <b>Shortcuts</b>, or <b>Alt + 9</b>, to see them all.'), 'info', { side: 'left', ms: 1800 });
        await t.press('Alt+9', { label: 'ALT + 9', after: 900 });
        await t.page.waitForSelector('#rpos-dialog #system_shortcuts', { timeout: 10000 }).catch(() => {});
        await t.wait(1200);
        await t.say(l('Ito ang mga ito. Isara gamit ang <b>Esc</b>.', 'Here they are. Close it with <b>Esc</b>.'), 'info', { side: 'left', ms: 2400 });
        await t.press('Escape', { label: 'ESC', after: 900 });
        await t.say(l('<b>Alt + 1</b>: sa kahon ng item. I-type ang item, piliin gamit ang ↓ at <b>Enter</b>.', '<b>Alt + 1</b>: to the item box. Type the item, pick it with ↓ and <b>Enter</b>.'), 'info', { side: 'left' });
        await t.press('Alt+1', { label: 'ALT + 1' });
        await t.page.keyboard.type('Parace', { delay: 120 });
        await t.page.locator('.rpos-suggest[data-for="item"] .rpos-suggest-item').first().waitFor({ timeout: 10000 });
        await t.wait(600);
        await t.press('ArrowDown', { label: '↓', ms: 600 });
        await t.press('Enter', { label: 'ENTER' });
        await t.page.waitForSelector('#register .rpos-stepper', { timeout: 10000 });
        await t.wait(800);
        await t.say(l('<b>Alt + 5</b>: sa kahon ng bayad. I-type ang perang ibinigay.', '<b>Alt + 5</b>: to the payment box. Type the cash given.'), 'info', { side: 'left' });
        await t.press('Alt+5', { label: 'ALT + 5' });
        await t.page.keyboard.type('100', { delay: 160 });
        await t.wait(600);
        await t.say(l('<b>Alt + 7</b>: idinadagdag ang bayad at tinatapos ang benta.', '<b>Alt + 7</b>: adds the payment and completes the sale.'), 'success', { side: 'left' });
        await t.press('Alt+7', { label: 'ALT + 7', after: 0 });
        await t.page.waitForURL(/sales\/receipt\//, { timeout: 15000 }).catch(() => {});
        await t.page.waitForSelector('#rpos-tut-print', { timeout: 8000 }).catch(() => {});
        await t.wait(600);
        if (await t.page.locator('#rpos-tut-print-go').count()) { await t.click('#rpos-tut-print-go', { ms: 800, after: 0 }); }
        await t.page.waitForURL(/\/sales$/, { timeout: 15000 }).catch(() => {});
        await t.wait(600);
        await t.say(l('Iba pa: <b>Alt + 2</b> customer, <b>Alt + 3</b> i-hold, <b>Alt + 4</b> naka-hold, <b>Alt + 6</b> bayad, <b>Esc</b> kanselahin ang benta.', 'More: <b>Alt + 2</b> customer, <b>Alt + 3</b> suspend, <b>Alt + 4</b> suspended, <b>Alt + 6</b> add payment, <b>Esc</b> cancel the sale.'), 'info', { side: 'left', ms: 2600 });
        await t.end(l('Mabilis na ang benta, walang mouse!', 'A fast sale, no mouse!'));
    },
};
