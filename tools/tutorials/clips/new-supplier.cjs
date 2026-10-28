// Bagong supplier: the company, its TIN, and what BIR needs (payee type, VAT status, the ATC for the 2307) (#146;
// Taglish or English; suppliers)
module.exports = {
    lead: { tl: 'Ang bagong supplier, ang TIN nito, at ang kailangan ng BIR para sa 2307.', en: 'A new supplier, its TIN, and what the BIR needs for the 2307.' },
    async run(t) {
        const l = t.l;
        const n = String(Date.now()).slice(-3);
        await t.go('suppliers');
        await t.title(l('Bagong supplier', 'A new supplier'), l('Mga supplier · TIN, VAT, ATC', 'Suppliers · TIN, VAT, ATC'));
        await t.say(l('Sa <b>Mga supplier</b>, pindutin ang <b>Bagong supplier</b>.', 'In <b>Suppliers</b>, press <b>New Supplier</b>.'), 'info', { side: 'left' });
        await t.click(t.page.locator('button.modal-dlg[hx-get$="suppliers/view"]').first(), { after: 0 });
        await t.page.waitForSelector('#rpos-dialog [name="company_name"]', { timeout: 10000 });
        await t.wait(900);
        await t.say(l('Ang pangalan ng kompanya.', "The company's name."), 'info', { side: 'left' });
        await t.type('#rpos-dialog [name="company_name"]', 'SAMPLE Medical Supply ' + n, { delay: 70, after: 500 });
        await t.say(l('Ang kanyang <b>TIN</b>, nasa resibo o DR nila.', 'Its <b>TIN</b>, from its receipt or DR.'), 'info', { side: 'left' });
        await t.type('#rpos-dialog [name="tax_id"]', '123-456-789-000', { delay: 80, after: 500 });
        await t.page.locator('#rpos-dialog #supplier_bir_info').scrollIntoViewIfNeeded().catch(() => {});
        await t.say(l('Para sa BIR: korporasyon o indibidwal, at kung VAT-registered.', 'For the BIR: a corporation or an individual, and whether it is VAT-registered.'), 'info', { side: 'left', ms: 1800 });
        await t.choose('#rpos-dialog [name="bir_payee_type"]', 'C');
        await t.choose('#rpos-dialog [name="bir_vat_status"]', 'V');
        await t.say(l('Ang <b>ATC</b>: ang code sa 2307 na ibinibigay nila sa iyo.', 'The <b>ATC</b>: the code on the 2307 they give you.'), 'info', { side: 'left', ms: 1700 });
        await t.point('#rpos-dialog [name="bir_atc"]', { ms: 1300 });
        await t.unbox();
        await t.say(l('Pindutin ang <b>I-submit</b>.', 'Press <b>Submit</b>.'), 'success', { side: 'left' });
        await t.click('#rpos-dialog [data-rpos-dialog-action="submit"]', { after: 2000 });
        await t.end(l('Nakatala na ang supplier!', 'The supplier is on the list!'));
    },
};
