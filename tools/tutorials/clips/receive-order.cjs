// Tanggapin ang order sa supplier: the order's page, Receive, its lines filled in Receivings, check what came, Finish
// (#146; Taglish or English; receivings). Needs an order still open (the supplier-order tutorial makes them).
module.exports = {
    lead: { tl: 'Pagdating ng order: buksan ito, pindutin ang Receive, at nakahanda na ang mga linya.', en: 'When the order comes: open it, press Receive, and its lines are filled in.' },
    async run(t) {
        const l = t.l;
        await t.reset();
        const order = t.value("SELECT order_id FROM rpos_orders WHERE status IN ('open', 'sent', 'partial') ORDER BY order_id DESC LIMIT 1");
        if (!order) { throw new Error('no open supplier order in the tutorial shop (record supplier-order first)'); }
        await t.go('orders');
        await t.title(l('Tanggapin ang order', 'Receiving an order'), l('Mga order sa supplier · Receive', 'Supplier orders · Receive'));
        await t.say(l('Dumating ang order? Sa <b>Mga order</b>, buksan ito.', 'The order came? In <b>Orders</b>, open it.'), 'info', { side: 'right' });
        await t.click(t.page.locator('a[href$="orders/show/' + order + '"]').first(), { after: 0 });
        await t.page.waitForURL(/orders\/show\//, { timeout: 15000 });
        await t.wait(900);
        await t.say(l('Pindutin ang <b>Receive</b>.', 'Press <b>Receive</b>.'), 'info', { side: 'right' });
        await t.click('#rpos-order-receive', { after: 0 });
        await t.page.waitForURL(/\/receivings/, { timeout: 15000 });
        await t.page.waitForSelector('input[name="quantity"]', { timeout: 10000 });
        await t.wait(1000);
        await t.say(l('Nakahanda na ang supplier at ang mga item ng order. Bilangin ang dumating at itama kung kulang.', "The order's supplier and items are filled in. Count what came and correct any short."), 'info', { side: 'left', ms: 2200 });
        await t.point('input[name="quantity"]', { ms: 1300 });
        await t.unbox();
        await t.say(l('I-type ang numero ng <b>DR</b>.', 'Type the <b>DR</b> number.'), 'info', { side: 'left' });
        await t.type('#recv_reference', 'DR-' + String(Date.now()).slice(-5), { delay: 100, after: 500 });
        await t.say(l('Pindutin ang <b>Tapusin</b>: nadagdag ang stock at naka-receive na ang order.', 'Press <b>Finish</b>: the stock goes up and the order is received.'), 'success', { side: 'left', ms: 1700 });
        await t.click('#finish_receiving_button', { after: 0 });
        await t.page.waitForURL(/receivings\/receipt\//, { timeout: 15000 }).catch(() => {});
        await t.page.waitForSelector('#rpos-tut-print', { timeout: 6000 }).catch(() => {});
        if (await t.page.locator('#rpos-tut-print').count()) {
            await t.click('#rpos-tut-print-go', { ms: 900, after: 0 });
            await t.page.waitForURL(/\/receivings$/, { timeout: 15000 }).catch(() => {});
        }
        await t.end(l('Natanggap na ang order!', 'The order is received!'));
    },
};
