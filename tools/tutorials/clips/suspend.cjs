// I-hold ang benta: a sale held (Suspend) for a customer coming back, the register free, the sale finished later
// (Suspended > Unsuspend) (#146; Taglish or English). Recorded as a cashier (Ana, tools/tutorials: TUTORIAL_USER=ana):
// her own held sales only (#218, #220); the owner (the Employees permission) sees every cashier's.
module.exports = {
    lead: { tl: 'I-hold ang benta habang wala pa ang customer, at ituloy ito pagbalik niya.', en: 'Hold a sale while the customer is away, and finish it when they are back.' },
    async run(t) {
        const l = t.l;
        await t.reset();
        await t.go('sales');
        await t.title(l('I-hold ang benta', 'Hold a sale'), l('Kahera · I-hold at Ituloy', 'Register · Hold and Resume'));
        await t.say(l('May customer na babalik mamaya? I-ring muna ang mga item gaya ng dati.', 'A customer will come back later? Ring up the items as usual.'), 'info', { side: 'left' });
        await t.type('#item', 'Vitamin', { delay: 110, after: 900 });
        await t.click('.rpos-suggest[data-for="item"] .rpos-suggest-item', { after: 1200 });
        await t.say(l('Pindutin ang <b>I-hold</b>. Malinis na ulit ang Kahera para sa susunod na customer.', 'Press <b>Hold</b>. The register is clear for the next customer.'), 'info', { side: 'left' });
        await t.click('#suspend_sale_button', { after: 1500 });
        await t.say(l('Pagbalik ng customer, pindutin ang <b>Naka-hold</b>.', 'When the customer is back, press <b>On hold</b>.'), 'info', { side: 'left' });
        await t.click('#show_suspended_sales_button', { after: 0 });
        await t.page.waitForSelector('#rpos-dialog button[hx-post$="sales/unsuspend"]', { timeout: 10000 });
        await t.wait(900);
        await t.say(l('Ang mga hinold mo lang ang nandito. Ang may-ari ang nakakakita ng sa lahat ng kahera.', 'Only your own held sales are here. The owner sees every cashier\'s.'), 'info', { side: 'left', ms: 1600 });
        await t.say(l('Hanapin ang benta sa listahan, saka pindutin ang <b>Ituloy</b>.', 'Find the sale in the list, then press <b>Resume</b>.'), 'info', { side: 'left' });
        // the seeded shop has other sales on hold: resume the one just held (the newest)
        const held = String(t.value("SELECT MAX(sale_id) AS id FROM sales WHERE sale_status = 1"));
        await t.click('#rpos-dialog button[hx-post$="sales/unsuspend"][hx-vals*=\'"' + held + '"\']', { after: 1400 });
        await t.say(l('Balik na ang mga item. Tanggapin ang bayad gaya ng dati.', 'The items are back. Take the payment as usual.'), 'info', { side: 'left' });
        const cash = await t.point('#amount_tendered', { ms: 300 });
        await cash.fill('');
        await cash.pressSequentially('100', { delay: 140 });
        await t.click('#add_payment_button', { after: 1200 });
        await t.say(l('Pindutin ang <b>Tapusin</b>.', 'Press <b>Finish sale</b>.'), 'info', { side: 'left' });
        await t.click('#finish_sale_button', { after: 0 });
        await t.page.waitForURL(/sales\/receipt\//, { timeout: 15000 });
        await t.page.waitForSelector('#rpos-tut-print', { timeout: 8000 }).catch(() => {});
        await t.wait(500);
        await t.click('#rpos-tut-print-go', { ms: 900, after: 0 });
        await t.page.waitForURL(/\/sales$/, { timeout: 15000 }).catch(() => {});
        await t.wait(500);
        await t.end(l('Naituloy at natapos ang benta!', 'The held sale is done!'));
    },
};
