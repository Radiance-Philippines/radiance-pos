// Pagtanggap ng stock (Receiving): the supplier, the items with how many came and their cost, the DR, Complete
// (Taglish or English, #142)
// Since #205 / #195 the DR goes on its receiving (Attach its DR) or comes in as a photo (Upload DR) (#220)
module.exports = {
    async run(t) {
        const l = t.l;
        await t.reset();
        await t.go('receivings');
        await t.title(l('Pagtanggap ng stock', 'Receiving stock'), l('Receiving · mula sa supplier', 'Receiving · from the supplier'));
        await t.say(l('Pagdating ng delivery, buksan ang <b>Receiving</b> sa menu.', 'When the delivery comes, open <b>Receiving</b> in the menu.'), 'info', { side: 'left' });
        await t.point('a[href$="/receivings"]:has-text("Receiving")', { ms: 900 });
        await t.say(l('Piliin ang supplier: i-type ang pangalan nito.', 'Choose the supplier: type its name.'));
        await t.type('#supplier', 'Western Visayas', { delay: 90, after: 900 });
        await t.click('.rpos-suggest[data-for="supplier"] .rpos-suggest-item', { after: 0 });
        await t.page.waitForSelector('#remove_supplier_button', { timeout: 10000 });
        await t.wait(1000);
        await t.say(l('I-type o i-scan ang bawat item na dumating.', 'Type or scan each item that came.'));
        await t.type('#item', 'Ascorbic Acid 500', { delay: 100, after: 900 });
        await t.click('.rpos-suggest[data-for="item"] .rpos-suggest-item', { after: 1300 });
        await t.say(l('Ilagay kung ilan ang dumating.', 'Type how many came.'));
        const qty = await t.point('input[name="quantity"]', { ms: 300 });
        await qty.fill('');
        await qty.pressSequentially('24', { delay: 160 });
        await qty.press('Tab');
        await t.unbox();
        await t.wait(1100);
        await t.say(l('Tingnan ang <b>cost</b> at ang <b>SRP</b>. Palitan kung nagbago ang presyo ng supplier.', 'Check the <b>cost</b> and the <b>SRP</b>. Change them if the supplier\'s price changed.'));
        await t.point('input[name="cost"]', { ms: 1300 });
        await t.unbox();
        await t.say(l('I-type ang numero ng <b>DR o invoice</b> ng supplier.', 'Type the supplier\'s <b>DR or invoice</b> number.'));
        await t.type('#recv_reference', 'DR-10457', { delay: 110, after: 600 });
        await t.say(l('Pindutin ang <b>Tapusin</b>. Kusang nadagdag ang stock.', 'Press <b>Finish</b>. The stock goes up by itself.'), 'success');
        await t.click('#finish_receiving_button', { after: 0 });
        await t.page.waitForURL(/receivings\/receipt\//, { timeout: 15000 }).catch(() => {});
        await t.page.waitForSelector('#rpos-tut-print', { timeout: 6000 }).catch(() => {});
        await t.wait(500);
        if (await t.page.locator('#rpos-tut-print').count()) {
            await t.say(l('Lalabas ang resibo ng receiving. Pindutin ang <b>Print</b>.', 'The receiving\'s receipt comes up. Press <b>Print</b>.'), 'success');
            await t.click('#rpos-tut-print-go', { ms: 1200, after: 0 });
            await t.page.waitForURL(/\/receivings$/, { timeout: 15000 }).catch(() => {});
            await t.wait(600);
        }
        // the DR (#205): on its receiving, or read from its photo for someone else to approve (#195, #196)
        await t.say(l('Itago rin ang papel na DR: sa resibo ng receiving, pindutin ang <b>I-attach ang DR nito</b>.', 'Keep the paper DR too: on the receiving\'s receipt, press <b>Attach its DR</b>.'), 'info', { side: 'left', ms: 1800 });
        if (!/\/receivings$/.test(new URL(t.page.url()).pathname)) { await t.go('receivings'); }
        await t.page.waitForSelector('#rpos-upload-dr', { timeout: 8000 }).catch(() => {});
        if (await t.page.locator('#rpos-upload-dr').count()) {
            await t.say(l('May litrato na ng DR? <b>Mag-upload ng DR</b>: babasahin ng POS ang mga linya, at ibang tao ang mag-a-approve.', 'Already have a photo of the DR? <b>Upload DR</b>: the POS reads its lines, and someone else approves it.'), 'info', { side: 'left', ms: 2000 });
            await t.point('#rpos-upload-dr', { ms: 1600 });
            await t.unbox();
        }
        await t.end(l('Nadagdag na ang stock!', 'The stock is in!'));
    },
};
