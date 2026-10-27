// Paano magbenta: an item, its quantity, the cash, Complete, the receipt
module.exports = {
    title: ['Paano magbenta', 'Kahera · Resibo ng benta'],
    async run(t) {
        await t.reset();
        await t.go('sales');
        await t.title('Paano magbenta', 'Kahera · Resibo ng benta');
        await t.say('Buksan ang <b>Kahera</b> sa menu.');
        await t.point('nav a[href$="/sales"], a[href$="/sales"]:has-text("Kahera")');
        await t.say('I-type ang pangalan ng item, o i-scan ang barcode nito.');
        await t.type('#item', 'Parace', { delay: 110, after: 900 });
        await t.say('Piliin ang item sa listahan.');
        await t.click('.rpos-suggest[data-for="item"] .rpos-suggest-item', { after: 1200 });
        await t.say('Ilang piraso? Pindutin ang <b>+</b> para dagdagan.');
        await t.click('#register .rpos-stepper-btn[data-rpos-step="1"]', { after: 900 });
        await t.click('#register .rpos-stepper-btn[data-rpos-step="1"]', { after: 1200 });
        await t.say('I-type ang perang ibinigay ng customer.');
        const cash = await t.point('#amount_tendered', { ms: 300 });
        await cash.fill('');
        await cash.pressSequentially('100', { delay: 160 });
        await t.unbox();
        await t.wait(500);
        await t.say('Pindutin ang <b>Magdagdag ng bayad</b>.');
        await t.click('#add_payment_button', { after: 1400 });
        await t.say('Makikita ang sukli. Pindutin ang <b>Tapusin</b>.', 'info', { side: 'left' });
        await t.click('#finish_sale_button', { after: 0 });
        await t.page.waitForURL(/sales\/receipt\//, { timeout: 15000 });
        await t.page.waitForSelector('#rpos-tut-print', { timeout: 8000 }).catch(() => {});
        await t.wait(500);
        await t.say('Lalabas ang resibo at ang Print. Pindutin ang <b>Print</b>.', 'success', { side: 'left' });
        await t.click('#rpos-tut-print-go', { ms: 1200, after: 0 });
        await t.page.waitForURL(/\/sales$/, { timeout: 15000 }).catch(() => {});
        await t.wait(600);
        await t.say('Balik sa Kahera, handa na para sa susunod na customer.', 'success', { ms: 2200 });
        await t.end('Tapos na ang benta!');
    },
};
