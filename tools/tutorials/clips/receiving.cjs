// Pagtanggap ng stock (Receiving): the supplier, the items with how many came and their cost, the DR, Complete
module.exports = {
    title: ['Pagtanggap ng stock', 'Receiving · mula sa supplier'],
    async run(t) {
        await t.reset();
        await t.go('receivings');
        await t.title('Pagtanggap ng stock', 'Receiving · mula sa supplier');
        await t.say('Pagdating ng delivery, buksan ang <b>Receiving</b> sa menu.', 'info', { side: 'left' });
        await t.point('a[href$="/receivings"]:has-text("Receiving")', { ms: 900 });
        await t.say('Piliin ang supplier: i-type ang pangalan nito.');
        await t.type('#supplier', 'SAMPLE Pharma', { delay: 90, after: 900 });
        await t.click('.rpos-suggest[data-for="supplier"] .rpos-suggest-item', { after: 0 });
        await t.page.waitForSelector('button:has-text("Alisin Supplier")', { timeout: 10000 });
        await t.wait(1000);
        await t.say('I-type o i-scan ang bawat item na dumating.');
        await t.type('#item', 'Vitamin C', { delay: 100, after: 900 });
        await t.click('.rpos-suggest[data-for="item"] .rpos-suggest-item', { after: 1300 });
        await t.say('Ilagay kung ilan ang dumating.');
        const qty = await t.point('input[name="quantity"]', { ms: 300 });
        await qty.fill('');
        await qty.pressSequentially('24', { delay: 160 });
        await qty.press('Tab');
        await t.unbox();
        await t.wait(1100);
        await t.say('Tingnan ang <b>cost</b> at ang <b>SRP</b>. Palitan kung nagbago ang presyo ng supplier.');
        await t.point('input[name="cost"]', { ms: 1300 });
        await t.unbox();
        await t.say('I-type ang numero ng <b>DR o invoice</b> ng supplier.');
        await t.type('#recv_reference', 'DR-10457', { delay: 110, after: 600 });
        await t.say('Pindutin ang <b>Tapusin</b>. Kusang nadagdag ang stock.', 'success');
        await t.click('#finish_receiving_button', { after: 0 });
        await t.page.waitForURL(/receivings\/receipt\//, { timeout: 15000 }).catch(() => {});
        await t.page.waitForSelector('#rpos-tut-print', { timeout: 6000 }).catch(() => {});
        await t.wait(500);
        if (await t.page.locator('#rpos-tut-print').count()) {
            await t.say('Lalabas ang resibo ng receiving. Pindutin ang <b>Print</b>.', 'success');
            await t.click('#rpos-tut-print-go', { ms: 1200, after: 0 });
            await t.page.waitForURL(/\/receivings$/, { timeout: 15000 }).catch(() => {});
            await t.wait(600);
        }
        await t.end('Nadagdag na ang stock!');
    },
};
