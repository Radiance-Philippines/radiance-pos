// Bagong customer: the name, the phone, the SC/PWD discount code so the register gives it by itself (#146; Taglish or
// English; needs customers)
module.exports = {
    lead: { tl: 'Bagong customer, at ang SC/PWD discount code para kusang maibigay ang 20%.', en: 'A new customer, and the SC/PWD code so the 20% is given by itself.' },
    async run(t) {
        const l = t.l;
        const n = String(Date.now()).slice(-3);
        await t.go('customers');
        await t.title(l('Bagong customer', 'A new customer'), l('Mga customer · pangalan, numero, SC/PWD', 'Customers · name, number, SC/PWD'));
        await t.say(l('Sa <b>Mga customer</b>, pindutin ang <b>Bagong customer</b>.', 'In <b>Customers</b>, press <b>New Customer</b>.'), 'info', { side: 'left' });
        await t.click(t.page.locator('button.modal-dlg[hx-get$="customers/view"]').first(), { after: 0 });
        await t.page.waitForSelector('#rpos-dialog [name="first_name"]', { timeout: 10000 });
        await t.wait(900);
        await t.say(l('I-type ang pangalan at apelyido.', 'Type the first and last name.'), 'info', { side: 'left' });
        await t.type('#rpos-dialog [name="first_name"]', 'Lourdes', { delay: 90, after: 300 });
        await t.type('#rpos-dialog [name="last_name"]', 'Mendoza (SAMPLE ' + n + ')', { delay: 70, after: 500 });
        await t.say(l('Ang numero ng telepono, para sa resibo sa SMS o email.', 'The phone number, for receipts and reminders.'), 'info', { side: 'left' });
        await t.type('#rpos-dialog [name="phone_number"]', '0917 555 0' + n, { delay: 80, after: 500 });
        await t.say(l('Senior o PWD? Piliin ang kanyang <b>discount code</b>: kusang ibibigay ng Kahera ang 20% at hihingin ang ID.', 'A senior or PWD? Choose their <b>discount code</b>: the register gives the 20% by itself and asks for the ID.'), 'info', { side: 'left', ms: 2200 });
        await t.choose('#rpos-dialog [name="discount_code"]', 'SC');
        await t.say(l('Pindutin ang <b>I-submit</b>.', 'Press <b>Submit</b>.'), 'success', { side: 'left' });
        await t.click('#rpos-dialog [data-rpos-dialog-action="submit"]', { after: 2000 });
        await t.say(l('Sa Kahera, i-type lang ang pangalan niya sa kahon ng customer.', 'At the register, just type their name in the customer box.'), 'info', { side: 'left', ms: 1600 });
        await t.end(l('Nakatala na ang customer!', 'The customer is on the list!'));
    },
};
