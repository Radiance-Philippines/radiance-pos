// Benta sa senior at PWD: the customer, the ID number, the 20% and the VAT exemption on their own
module.exports = {
    title: ['Benta sa senior at PWD', 'Kahera · 20% discount at walang VAT'],
    async run(t) {
        await t.reset();
        await t.go('sales');
        await t.title('Benta sa senior at PWD', 'Kahera · 20% discount at walang VAT');
        await t.say('Sa kahon ng customer, i-type ang pangalan ng senior o PWD.', 'info', { side: 'left' });
        await t.type('#customer', 'Remed', { delay: 110, after: 900 });
        await t.say('Piliin siya sa listahan.');
        await t.click('.rpos-suggest[data-for="customer"] .rpos-suggest-item', { after: 0 });
        await t.page.waitForSelector('#remove_customer_button', { timeout: 10000 });
        await t.wait(900);
        await t.say('Ilagay ang numero ng kanyang <b>OSCA o PWD ID</b>. Kailangan ito bago matapos ang benta.');
        const id = await t.point('#rpos-buyer-id-number', { ms: 300 });
        await id.fill('');
        await id.pressSequentially('OSCA-0123-4567', { delay: 90 });
        await t.unbox();
        await t.wait(500);
        await t.say('I-type o i-scan ang gamot.');
        await t.type('#item', 'Losar', { delay: 110, after: 900 });
        await t.click('.rpos-suggest[data-for="item"] .rpos-suggest-item', { after: 1300 });
        await t.say('Kusang naibawas ang <b>20%</b>, at walang VAT ang gamot ng senior.', 'success', { side: 'left', ms: 1500 });
        await t.point(t.page.getByText('VAT-exempt na benta').first(), { ms: 1500 });
        await t.unbox();
        await t.say('I-type ang perang ibinigay, saka <b>Magdagdag ng bayad</b>.');
        const cash = await t.point('#amount_tendered', { ms: 250 });
        await cash.fill('');
        await cash.pressSequentially('100', { delay: 140 });
        await t.click('#add_payment_button', { after: 1300 });
        await t.say('Pindutin ang <b>Tapusin</b>.');
        await t.click('#finish_sale_button', { after: 0 });
        await t.page.waitForURL(/sales\/receipt\//, { timeout: 15000 });
        await t.page.waitForSelector('#rpos-tut-print', { timeout: 8000 }).catch(() => {});
        await t.wait(500);
        await t.say('Nasa resibo ang ID, ang pangalan at ang discount. Pindutin ang <b>Print</b>.', 'success');
        await t.click('#rpos-tut-print-go', { ms: 1200, after: 0 });
        await t.page.waitForURL(/\/sales$/, { timeout: 15000 }).catch(() => {});
        await t.wait(600);
        await t.end('Tapos ang benta sa senior!');
    },
};
