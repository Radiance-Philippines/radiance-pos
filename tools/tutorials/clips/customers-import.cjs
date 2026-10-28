// Mga customer mula sa CSV file (#146; Taglish or English; customers)
const path = require('path');
module.exports = {
    lead: { tl: 'Maraming customer nang sabay mula sa isang CSV file.', en: 'Many customers at once from a CSV file.' },
    async run(t) {
        const l = t.l;
        await t.go('customers');
        await t.title(l('Mga customer mula sa CSV', 'Customers from a CSV file'), l('Mga customer · Import', 'Customers · Import'));
        await t.say(l('Sa <b>Mga customer</b>, pindutin ang <b>Import CSV</b>.', 'In <b>Customers</b>, press <b>Import CSV</b>.'), 'info', { side: 'left' });
        await t.click(t.page.locator('button.modal-dlg[hx-get$="customers/csv_import"]').first(), { after: 0 });
        await t.page.waitForSelector('#rpos-dialog #file_path', { state: 'attached', timeout: 10000 });
        await t.wait(900);
        await t.say(l('I-download ang <b>template</b>: pangalan, email, contact number, address at discount.', 'Download the <b>template</b>: name, email, contact number, address and discount.'), 'info', { side: 'left', ms: 1800 });
        await t.point('#rpos-dialog a[href*="customers/csv"]', { ms: 1300 });
        await t.unbox();
        await t.say(l('Punan ito, i-save bilang CSV, at piliin ang file.', 'Fill it in, save it as CSV, and choose the file.'), 'info', { side: 'left' });
        await t.page.setInputFiles('#rpos-dialog #file_path', path.join(__dirname, '../files', l('Mga customer (SAMPLE).csv', 'Customers (SAMPLE).csv')));
        await t.wait(800);
        await t.say(l('Pindutin ang <b>I-submit</b>.', 'Press <b>Submit</b>.'), 'success', { side: 'left' });
        await t.click('#rpos-dialog [data-rpos-dialog-action="submit"]', { after: 2200 });
        await t.end(l('Nasa listahan na ang mga customer!', 'The customers are on the list!'));
    },
};
