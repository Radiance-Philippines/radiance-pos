// Mga item mula sa CSV file: the template, the file, the import, and what it says (#146; Taglish or English; items)
const path = require('path');
module.exports = {
    lead: { tl: 'Maraming item nang sabay mula sa isang CSV file: ang template, ang file, ang import.', en: 'Many items at once from a CSV file: the template, the file, the import.' },
    async run(t) {
        const l = t.l;
        await t.go('items');
        await t.title(l('Mga item mula sa CSV', 'Items from a CSV file'), l('Mga item · Import', 'Items · Import'));
        await t.say(l('Sa <b>Mga item</b>, pindutin ang <b>Import CSV</b>.', 'In <b>Items</b>, press <b>Import CSV</b>.'), 'info', { side: 'left' });
        await t.click(t.page.locator('button.modal-dlg[hx-get$="items/csv_import"]').first(), { after: 0 });
        await t.page.waitForSelector('#rpos-dialog #file_path', { state: 'attached', timeout: 10000 });
        await t.wait(900);
        await t.say(l('Una, i-download ang <b>template</b>: ang mga column na kailangan, kasama ang stock ng bawat branch.', 'First, download the <b>template</b>: the columns it needs, with each branch\'s stock.'), 'info', { side: 'left', ms: 2000 });
        await t.point('#rpos-dialog a[href*="generate_csv_file"]', { ms: 1300 });
        await t.unbox();
        await t.say(l('Punan ito sa Excel at i-save bilang CSV. Saka piliin ang file.', 'Fill it in Excel and save it as CSV. Then choose the file.'), 'info', { side: 'left', ms: 1700 });
        await t.page.setInputFiles('#rpos-dialog #file_path', path.join(__dirname, '../files', l('Mga item (SAMPLE).csv', 'Items (SAMPLE).csv')));
        await t.wait(800);
        await t.say(l('Pindutin ang <b>I-submit</b>. Sinusuri muna ang bawat linya: kung may mali, walang ipapasok at sasabihin kung alin.', 'Press <b>Submit</b>. Every line is checked first: if one is wrong, nothing goes in and it says which.'), 'success', { side: 'left', ms: 2400 });
        await t.click('#rpos-dialog [data-rpos-dialog-action="submit"]', { after: 2200 });
        await t.end(l('Nasa listahan na ang mga item!', 'The items are on the list!'));
    },
};
