// Benta sa senior at PWD: the customer, the ID number, the 20% and the VAT exemption on their own (Taglish or English, #142)
module.exports = {
    async run(t) {
        const l = t.l;
        await t.reset();
        await t.go('sales');
        await t.title(l('Benta sa senior at PWD', 'A senior or PWD sale'), l('Kahera · 20% discount at walang VAT', 'Register · the 20% discount and no VAT'));
        await t.say(l('Sa kahon ng customer, i-type ang pangalan ng senior o PWD.', 'In the customer box, type the senior\'s or PWD\'s name.'), 'info', { side: 'left' });
        await t.type('#customer', 'Remed', { delay: 110, after: 900 });
        await t.say(l('Piliin siya sa listahan.', 'Pick them in the list.'));
        await t.click('.rpos-suggest[data-for="customer"] .rpos-suggest-item', { after: 0 });
        await t.page.waitForSelector('#remove_customer_button', { timeout: 10000 });
        await t.wait(900);
        await t.say(l('Ilagay ang numero ng kanyang <b>OSCA o PWD ID</b>. Kailangan ito bago matapos ang benta.', 'Type their <b>OSCA or PWD ID</b> number. It is needed before the sale is completed.'));
        const id = await t.point('#rpos-buyer-id-number', { ms: 300 });
        await id.fill('');
        await id.pressSequentially('OSCA-0123-4567', { delay: 90 });
        await t.unbox();
        await t.wait(500);
        await t.say(l('I-type o i-scan ang gamot.', 'Type or scan the medicine.'));
        await t.type('#item', 'Losar', { delay: 110, after: 900 });
        await t.click('.rpos-suggest[data-for="item"] .rpos-suggest-item', { after: 1300 });
        await t.say(l('Kusang naibawas ang <b>20%</b>, at walang VAT ang gamot ng senior.', 'The <b>20%</b> comes off by itself, and the senior\'s medicine has no VAT.'), 'success', { side: 'left', ms: 1500 });
        await t.point('#rpos-vat-exempt', { ms: 1500 });
        await t.unbox();
        await t.say(l('I-type ang perang ibinigay, saka <b>Magdagdag ng bayad</b>.', 'Type the cash given, then <b>Take payment</b>.'));
        const cash = await t.point('#amount_tendered', { ms: 250 });
        await cash.fill('');
        await cash.pressSequentially('100', { delay: 140 });
        await t.click('#add_payment_button', { after: 1300 });
        await t.say(l('Pindutin ang <b>Tapusin</b>.', 'Press <b>Finish sale</b>.'));
        await t.click('#finish_sale_button', { after: 0 });
        await t.page.waitForURL(/sales\/receipt\//, { timeout: 15000 });
        await t.page.waitForSelector('#rpos-tut-print', { timeout: 8000 }).catch(() => {});
        await t.wait(500);
        await t.say(l('Nasa resibo ang ID, ang pangalan at ang discount. Pindutin ang <b>Print</b>.', 'The receipt shows the ID, the name and the discount. Press <b>Print</b>.'), 'success');
        await t.click('#rpos-tut-print-go', { ms: 1200, after: 0 });
        await t.page.waitForURL(/\/sales$/, { timeout: 15000 }).catch(() => {});
        await t.wait(600);
        await t.end(l('Tapos ang benta sa senior!', 'The senior\'s sale is done!'));
    },
};
