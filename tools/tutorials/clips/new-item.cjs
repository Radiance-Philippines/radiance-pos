// Bagong item: its name, barcode, category, cost and price; its stock comes in by a receiving (#146; Taglish or
// English; needs items)
module.exports = {
    lead: { tl: 'Bagong item: pangalan, barcode, kategorya, puhunan at presyo.', en: 'A new item: its name, barcode, category, cost and price.' },
    async run(t) {
        const l = t.l;
        const code = 'SAMPLE-' + String(Date.now()).slice(-6);
        await t.go('items');
        await t.title(l('Bagong item', 'A new item'), l('Mga item · pangalan, barcode, presyo', 'Items · name, barcode, price'));
        await t.say(l('Sa <b>Mga item</b>, pindutin ang <b>Bagong item</b>.', 'In <b>Items</b>, press <b>New Item</b>.'), 'info', { side: 'left' });
        await t.click(t.page.locator('button.modal-dlg[hx-get$="items/view"]').first(), { after: 0 });
        await t.page.waitForSelector('#rpos-dialog #item_form [name="name"]', { timeout: 10000 });
        await t.wait(900);
        await t.say(l('I-type ang pangalan ng item, gaya ng nasa kahon nito.', 'Type the item\'s name, as on its box.'), 'info', { side: 'left' });
        await t.type('#rpos-dialog [name="name"]', l('Ascorbic Acid 500mg tablet (SAMPLE)', 'Ascorbic Acid 500mg tablet (SAMPLE)'), { delay: 55, after: 500 });
        await t.say(l('I-scan ang <b>barcode</b> nito, o i-type ang numero.', 'Scan its <b>barcode</b>, or type the number.'), 'info', { side: 'left' });
        await t.type('#rpos-dialog [name="item_number"]', code, { delay: 70, after: 500 });
        await t.say(l('Piliin o i-type ang <b>Kategorya</b>: dito nakabatay ang SC/PWD discount.', 'Pick or type its <b>Category</b>: the SC/PWD discount follows it.'), 'info', { side: 'left' });
        await t.type('#rpos-dialog [name="category"]', 'MED', { delay: 110, after: 600 });
        await t.say(l('Ilagay ang <b>puhunan</b> at ang <b>presyong benta</b>.', 'Type the <b>cost</b> and the <b>selling price</b>.'), 'info', { side: 'left' });
        await t.type('#rpos-dialog [name="cost_price"]', '1.20', { delay: 120, after: 300 });
        await t.type('#rpos-dialog [name="unit_price"]', '2.50', { delay: 120, after: 600 });
        await t.say(l('Wala pang stock ang bagong item: papasok ito sa <b>Receiving</b> pagdating ng delivery.', 'A new item has no stock yet: it comes in by a <b>Receiving</b> when the delivery arrives.'), 'info', { side: 'left', ms: 1800 });
        await t.say(l('Pindutin ang <b>I-submit</b>.', 'Press <b>Submit</b>.'), 'success', { side: 'left' });
        await t.click('#rpos-dialog [data-rpos-dialog-action="submit"]', { after: 2200 });
        await t.end(l('Nasa listahan na ang bagong item!', 'The new item is on the list!'));
    },
};
