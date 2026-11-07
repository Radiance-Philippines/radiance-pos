// Cash count, Shift 1 and Shift 2 (#176; owner, 2026-10-31: the opening and the closing of both shifts, on the seeded
// shop, so the closing is seen matched against the shift's own sales): Ana opens Shift 1, sells (cash, GCash), closes
// it against what the drawer should hold; Benjie takes over and does the same for Shift 2. Recorded on a copy of the
// seeded demo (tools/seed-demo.php --build ... --until '<today> 06:00:00': yesterday's shifts done, today none yet),
// signed in as ana (TUTORIAL_USER=ana). Taglish or English (#142).
const PASS = process.env.TUTORIAL_PASS || 'tutorial-pw';

// Recorded with Settings > E-wallets off, as every shop starts (#212, #220); the seeded demo's is turned off for it
module.exports = {
    lead: { tl: 'Ang opening at closing ng Shift 1 at Shift 2: ang closing, tinapat sa benta ng shift; kusang lumalabas ang SHORT / OVER.', en: 'The opening and the closing of Shift 1 and Shift 2: each closing matched against the shift\'s sales; SHORT / OVER by itself.' },
    async run(t) {
        const l = t.l;
        const page = t.page;
        await t.reset();
        await t.go('cashups');
        await t.title(l('Cash count: Shift 1 at Shift 2', 'Cash count: Shift 1 and Shift 2'), l('Opening, mga benta, closing', 'The opening, the sales, the closing'));

        // ---- Shift 1: Ana opens it
        await t.say(l('Sa simula ng <b>Shift 1</b>, buksan ang <b>Cash count</b> sa menu.', 'At the start of <b>Shift 1</b>, open <b>Cash count</b> in the menu.'), 'info', { side: 'left' });
        await t.point('a[href$="/cashups"]:has-text("' + 'Cash count' + '")', { ms: 900 });
        await t.say(l('Pindutin ang <b>I-verify ang opening cash</b>.', 'Press <b>Verify the opening cash</b>.'));
        await t.click('button:has-text("opening cash")', { after: 1100 });
        await t.say(l('Bilangin ang pera sa drawer at i-type ang halaga.', 'Count the money in the drawer and type the amount.'), 'info', { side: 'left' });
        const open = await t.point('#rpos-dialog input[name="open_amount_cash"]', { ms: 300 });
        await open.fill('');
        await open.pressSequentially('2000', { delay: 160 });
        await t.unbox();
        await t.say(l('Pindutin ang <b>I-verify</b>. Bukas na ang Shift 1.', 'Press <b>Verify</b>. Shift 1 is open.'), 'success', { side: 'left' });
        await t.click('#rpos-dialog [data-rpos-dialog-action="submit"]', { after: 1600 });

        // ---- the shift's sales: one in cash, one by GCash
        await t.say(l('Magbenta gaya ng dati. Ito, bayad sa cash.', 'Sell as usual. This one is paid in cash.'));
        await t.go('sales');
        await sell(t, 'Multivit', 1, null, '200');
        await t.say(l('Isa pang benta, bayad sa GCash.', 'One more sale, paid by GCash.'));
        await sell(t, 'Face Mask', 2, 'GCash', '300');

        // ---- Shift 1: Ana closes it, against what the drawer should hold
        await t.go('cashups');
        await t.say(l('Kita sa Shift 1 kung magkano na dapat ang laman ng drawer.', 'Shift 1 shows what the drawer should hold by now.'), 'info', { side: 'left' });
        await t.point('.rpos-cashup-shift', { ms: 1600 });
        await t.unbox();
        await t.say(l('Sa dulo ng shift, pindutin ang <b>I-verify ang closing cash</b>.', 'At the end of the shift, press <b>Verify the closing cash</b>.'), 'info', { side: 'left' });
        await t.click('button:has-text("closing cash")', { after: 1300 });
        await t.say(l('Tinatapat ito sa benta ng shift: panimulang cash, dagdag ang benta na cash, bawas ang return at gastos.', 'It is matched against the shift\'s sales: the opening cash, plus the cash sales, less the returns and expenses.'), 'info', { side: 'left', ms: 2200 });
        await t.point('#rpos-dialog .rpos-cashup-sum', { ms: 2400 });
        await t.unbox();
        const expected = await money(page.locator('#rpos-dialog .rpos-cashup-expected td').first());
        await t.say(l('Bilangin ang drawer at i-type. Dito, kulang ng 10 piso.', 'Count the drawer and type it. Here it is 10 pesos short.'), 'info', { side: 'left' });
        const counted = await t.point('#rpos-dialog input[name="closed_amount_cash"]', { ms: 300 });
        await counted.fill('');
        await counted.pressSequentially(String(expected - 10), { delay: 150 });
        await t.unbox();
        await t.wait(700);
        await t.say(l('I-type ang GCash na natanggap, ayon sa GCash app.', 'Type the GCash received, as the GCash app shows it.'), 'info', { side: 'left' });
        const gcash = await t.point('#rpos-dialog input[name="gcash_counted"]', { ms: 300 });
        const gcashExpected = await money(page.locator('#rpos-dialog .rpos-cashup-gcash .rpos-cashup-sum td').first());
        await gcash.fill('');
        await gcash.pressSequentially(String(gcashExpected), { delay: 150 });
        await t.unbox();
        await t.wait(700);
        // #212: the shop tracks no e-wallet (every shop starts off); turned on, the wallet itself is counted here
        await t.say(l('Kung naka-on ang <b>Mga e-wallet</b> sa Settings, ang laman ng GCash wallet ang bibilangin dito.', 'With <b>E-wallets</b> turned on in Settings, the GCash wallet itself is counted here.'), 'info', { side: 'left', numbered: false, ms: 1800 });
        await t.say(l('Kusang lumalabas ang <b>SHORT</b> at kung magkano. Isulat kung bakit.', '<b>SHORT</b> shows by itself, and by how much. Write why.'), 'warning', { side: 'left', ms: 1600 });
        await t.point('#rpos-dialog .rpos-cashup-verdict', { ms: 1400 });
        await t.unbox();
        await t.type('#rpos-dialog textarea[name="remark"]', l('Maling sukli sa isang customer', 'Wrong change given to a customer'), { delay: 70, after: 600 });
        await t.say(l('Pindutin ang <b>I-verify</b>. Sarado na ang Shift 1.', 'Press <b>Verify</b>. Shift 1 is closed.'), 'success', { side: 'left' });
        await t.click('#rpos-dialog [data-rpos-dialog-action="submit"]', { after: 1800 });

        // ---- the handover: Ana signs out, Benjie signs in
        await t.say(l('Pagpalit ng shift: mag-log out si Ana, mag-log in si Benjie.', 'The next shift: Ana signs out, Benjie signs in.'), 'info', { side: 'left' });
        await t.click('.radiance-topbar-logout', { after: 0 });
        await page.waitForURL(/\/login/, { timeout: 15000 });
        await page.waitForLoadState('load');
        await t.wait(900);
        await t.type('#input-username', 'benjie', { delay: 90, after: 300 });
        await t.type('#input-password', PASS, { delay: 60, after: 300 });
        await Promise.all([page.waitForURL((u) => !/\/login/.test(u.pathname), { timeout: 15000 }), t.click('[name=login-button]', { after: 0 })]);
        await page.waitForLoadState('load');
        await t.reset();
        await t.go('cashups');

        // ---- Shift 2: Benjie opens it, sells, closes it
        await t.say(l('Si Benjie: <b>I-verify ang opening cash</b> ng Shift 2.', 'Benjie: <b>Verify the opening cash</b> of Shift 2.'), 'info', { side: 'left' });
        await t.click('button:has-text("opening cash")', { after: 1100 });
        const open2 = await t.point('#rpos-dialog input[name="open_amount_cash"]', { ms: 300 });
        await open2.fill('');
        await open2.pressSequentially('2000', { delay: 160 });
        await t.unbox();
        await t.click('#rpos-dialog [data-rpos-dialog-action="submit"]', { after: 1500 });
        await t.say(l('Benta ng Shift 2.', 'Shift 2\'s sales.'));
        await t.go('sales');
        await sell(t, 'Ascorbic Acid Syrup', 2, null, '300');
        await t.go('cashups');
        await t.say(l('Sa pagsara: ang benta lang ng Shift 2 ang binibilang dito.', 'At the closing: only Shift 2\'s sales count here.'), 'info', { side: 'left' });
        await t.click('button:has-text("closing cash")', { after: 1300 });
        await t.point('#rpos-dialog .rpos-cashup-sum', { ms: 2200 });
        await t.unbox();
        const expected2 = await money(page.locator('#rpos-dialog .rpos-cashup-expected td').first());
        const counted2 = await t.point('#rpos-dialog input[name="closed_amount_cash"]', { ms: 300 });
        await counted2.fill('');
        await counted2.pressSequentially(String(expected2), { delay: 150 });
        await t.unbox();
        const gcash2 = page.locator('#rpos-dialog input[name="gcash_counted"]');
        if (await gcash2.count()) {
            await gcash2.fill('0');
        }
        await t.wait(700);
        await t.say(l('Tama ang bilang: walang kulang, walang sobra.', 'The count is right: nothing short, nothing over.'), 'success', { side: 'left' });
        await t.point('#rpos-dialog .rpos-cashup-verdict', { ms: 1200 });
        await t.unbox();
        await t.click('#rpos-dialog [data-rpos-dialog-action="submit"]', { after: 1800 });
        await t.say(l('Ang Shift 1 at Shift 2, bawat isa tinapat sa sarili nitong benta.', 'Shift 1 and Shift 2, each matched against its own sales.'), 'success', { side: 'left', ms: 1800 });
        await t.point('.rpos-cashup-shifts', { ms: 2400 });
        await t.unbox();
        await t.end(l('Tapat ang bawat shift sa benta nito!', 'Every shift checked against its sales!'));
    },
};

/** A sale at the register, on screen but quick: the item, how many, the payment type (null: Cash) and the amount paid */
async function sell(t, query, many, type, cash) {
    const page = t.page;
    await t.type('#item', query, { delay: 90, after: 800 });
    await t.click('.rpos-suggest[data-for="item"] .rpos-suggest-item', { after: 900 });
    for (let i = 1; i < many; i++) {
        await t.click('#register .rpos-stepper-btn[data-rpos-step="1"]', { after: 500 });
    }
    if (type !== null) {
        const value = await page.locator('#payment_types option').filter({ hasText: type }).first().getAttribute('value');
        await t.choose('#payment_types', value);
    }
    const tendered = await t.point('#amount_tendered', { ms: 250 });
    await tendered.fill('');
    await tendered.pressSequentially(cash, { delay: 120 });
    await t.unbox();
    await t.click('#add_payment_button', { after: 1000 });
    await t.click('#finish_sale_button', { after: 0 });
    await page.waitForURL(/sales\/receipt\//, { timeout: 15000 });
    await page.waitForSelector('#rpos-tut-print-go', { timeout: 8000 }).catch(() => {});
    await t.wait(400);
    await t.click('#rpos-tut-print-go', { ms: 700, after: 0 });
    await page.waitForURL(/\/sales$/, { timeout: 15000 }).catch(() => {});
    await t.wait(400);
}

/** An amount on the page ("₱2,045.50") as a number of pesos, centavos kept */
async function money(locator) {
    const text = (await locator.textContent({ timeout: 10000 })) || '';
    return Number(text.replace(/[^0-9.]/g, '')) || 0;
}
