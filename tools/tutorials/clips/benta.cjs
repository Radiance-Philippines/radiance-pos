// Paano magbenta: an item, its quantity, the cash, Finish sale, the receipt (Taglish, or English: t.l, #142)
module.exports = {
    async run(t) {
        const l = t.l;
        await t.reset();
        await t.go('sales');
        await t.title(l('Paano magbenta', 'How to ring a sale'), l('Kahera · Resibo ng benta', 'Register · Sales receipt'));
        await t.say(l('Buksan ang <b>Kahera</b> sa menu.', 'Open <b>Register</b> in the menu.'));
        await t.point('nav a[href$="/sales"], a[href$="/sales"]:has-text("' + l('Kahera', 'Register') + '")');
        await t.say(l('I-type ang pangalan ng item, o i-scan ang barcode nito.', 'Type the item\'s name, or scan its barcode.'));
        await t.type('#item', 'Paracetamol 500', { delay: 110, after: 900 });
        await t.say(l('Piliin ang item sa listahan.', 'Pick the item in the list.'));
        await t.click('.rpos-suggest[data-for="item"] .rpos-suggest-item', { after: 1200 });
        await t.say(l('Ilang piraso? Pindutin ang <b>+</b> para dagdagan.', 'How many? Press <b>+</b> to add more.'));
        await t.click('#register .rpos-stepper-btn[data-rpos-step="1"]', { after: 900 });
        await t.click('#register .rpos-stepper-btn[data-rpos-step="1"]', { after: 1200 });
        await t.say(l('I-type ang perang ibinigay ng customer.', 'Type the cash the customer gave.'));
        const cash = await t.point('#amount_tendered', { ms: 300 });
        await cash.fill('');
        await cash.pressSequentially('100', { delay: 160 });
        await t.unbox();
        await t.wait(500);
        await t.say(l('Pindutin ang <b>Magdagdag ng bayad</b>.', 'Press <b>Take payment</b>.'));
        await t.click('#add_payment_button', { after: 1400 });
        await t.say(l('Makikita ang sukli. Pindutin ang <b>Tapusin</b>.', 'The change shows. Press <b>Finish sale</b>.'), 'info', { side: 'left' });
        await t.click('#finish_sale_button', { after: 0 });
        await t.page.waitForURL(/sales\/receipt\//, { timeout: 15000 });
        await t.page.waitForSelector('#rpos-tut-print', { timeout: 8000 }).catch(() => {});
        await t.wait(500);
        await t.say(l('Lalabas ang resibo at ang Print. Pindutin ang <b>Print</b>.', 'The receipt and the print come up. Press <b>Print</b>.'), 'success', { side: 'left' });
        await t.click('#rpos-tut-print-go', { ms: 1200, after: 0 });
        await t.page.waitForURL(/\/sales$/, { timeout: 15000 }).catch(() => {});
        await t.wait(600);
        await t.say(l('Balik sa Kahera, handa na para sa susunod na customer.', 'Back at the register, ready for the next customer.'), 'success', { ms: 2200 });
        await t.end(l('Tapos na ang benta!', 'The sale is done!'));
    },
};
