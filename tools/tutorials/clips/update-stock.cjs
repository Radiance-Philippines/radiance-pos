// Update Inventory: an item's stock changed by hand (damaged, expired, a count that differs), with the reason picked
// from the list (#199: required) and a note (Taglish or English, #142, #220)
module.exports = {
    async run(t) {
        const l = t.l;
        await t.go('items');
        await t.title(l('I-update ang imbentaryo', 'Updating the inventory'), l('Mga item · nabasag, nag-expire, o kulang sa bilang', 'Items · damaged, expired, or a count that differs'));
        await t.say(l('Buksan ang <b>Mga item</b> at hanapin ang item.', 'Open <b>Items</b> and find the item.'), 'info', { side: 'left' });
        await t.type('input[name="search"]', 'Vitamin B1', { delay: 110, after: 300 });
        // the list redrawn for the search: one row left
        await t.page.waitForFunction(() => document.querySelectorAll('a[href*="items/inventory/"]').length === 1, null, { timeout: 15000 });
        await t.wait(900);
        await t.say(l('Pindutin ang <b>I-update ang imbentaryo</b> sa hilera ng item.', 'Press <b>Update stock</b> on the item\'s line.'));
        await t.click(t.page.locator('a[href*="items/inventory/"]').first(), { after: 1400 });
        await t.say(l('Makikita ang kasalukuyang dami sa stock.', 'The quantity in stock shows.'), 'info', { side: 'left' });
        await t.point('#rpos-dialog #quantity', { ms: 1300 });
        await t.say(l('Ibawas ang nasira: pindutin ang <b>−</b> o i-type ang <b>-2</b>.', 'Take off what was damaged: press <b>−</b> or type <b>-2</b>.'), 'info', { side: 'left' });
        const less = '#rpos-dialog button:has-text("−")';
        await t.click(less, { after: 450 });
        await t.click(less, { after: 900 });
        await t.say(l('Piliin ang <b>Dahilan</b>: dito, <b>Expired / sira</b>.', 'Pick the <b>Reason</b>: here, <b>Expired / damaged</b>.'), 'info', { side: 'left' });
        await t.choose('#rpos-dialog #reason', 'expired', { after: 900 });
        await t.say(l('Idagdag ang detalye, para alam ng may-ari.', 'Add the details, so the owner knows.'), 'info', { side: 'left' });
        await t.type('#rpos-dialog #trans_comment', l('2 nabasag sa estante', '2 broken on the shelf'), { delay: 75, after: 600 });
        await t.say(l('Pindutin ang <b>I-submit</b>. Naka-record ito sa kasaysayan ng item.', 'Press <b>Save</b>. It is kept in the item\'s history.'), 'success', { side: 'left' });
        await t.click('#rpos-dialog [data-rpos-dialog-action="submit"]', { after: 2000 });
        await t.end(l('Na-update na ang stock!', 'The stock is updated!'));
    },
};
