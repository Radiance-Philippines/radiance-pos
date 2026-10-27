// Update Inventory: an item's stock changed by hand (damaged, expired, a count that differs), with the reason
module.exports = {
    title: ['I-update ang imbentaryo', 'Mga item · Update Inventory'],
    async run(t) {
        await t.go('items');
        await t.title('I-update ang imbentaryo', 'Mga item · nabasag, nag-expire, o kulang sa bilang');
        await t.say('Buksan ang <b>Mga item</b> at hanapin ang item.', 'info', { side: 'left' });
        await t.type('input[name="search"]', 'Vitamin', { delay: 110, after: 300 });
        // the list redrawn for the search: one row left
        await t.page.waitForFunction(() => document.querySelectorAll('a[href*="items/inventory/"]').length === 1, null, { timeout: 15000 });
        await t.wait(900);
        await t.say('Pindutin ang <b>I-update ang imbentaryo</b> sa hilera ng item.');
        await t.click('a[href*="items/inventory/2"]', { after: 1400 });
        await t.say('Makikita ang kasalukuyang dami sa stock.', 'info', { side: 'left' });
        await t.point('#rpos-dialog #quantity', { ms: 1300 });
        await t.say('Ibawas ang nasira: pindutin ang <b>−</b> o i-type ang <b>-2</b>.', 'info', { side: 'left' });
        const less = '#rpos-dialog button:has-text("−")';
        await t.click(less, { after: 450 });
        await t.click(less, { after: 900 });
        await t.say('Isulat kung bakit, para alam ng may-ari.', 'info', { side: 'left' });
        await t.type('#rpos-dialog #trans_comment', '2 nabasag sa estante', { delay: 75, after: 600 });
        await t.say('Pindutin ang <b>I-submit</b>. Naka-record ito sa kasaysayan ng item.', 'success', { side: 'left' });
        await t.click('#rpos-dialog [data-rpos-dialog-action="submit"]', { after: 2000 });
        await t.end('Na-update na ang stock!');
    },
};
