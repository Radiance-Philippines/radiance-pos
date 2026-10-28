// Mga papel ng supplier: a DR photo filed from Receivings, read by the photo reader (its number, date, total and
// supplier filled in, checked), saved, matched to the receivings (#146; Taglish or English; the owner or an admin)
const path = require('path');
module.exports = {
    lead: { tl: 'Itago ang DR ng supplier: binabasa ng POS ang litrato at itinutugma sa mga receiving.', en: "Keep the supplier's DR: the POS reads the photo and matches it to the receivings." },
    async run(t) {
        const l = t.l;
        await t.go('receivings');
        await t.title(l('Mga papel ng supplier', 'Supplier papers'), l('Receiving · ang DR, binasa ng POS', 'Receivings · the DR, read by the POS'));
        await t.say(l('Itago ang bawat DR ng supplier sa POS. Sa <b>Receiving</b>, pindutin ang <b>Mga papel ng supplier</b>.', 'Keep every supplier DR in the POS. In <b>Receivings</b>, press <b>Supplier papers</b>.'), 'info', { side: 'left', ms: 1800 });
        await t.click('#rpos-supplier-papers', { after: 0 });
        await t.page.waitForURL(/supplier_papers/, { timeout: 15000 });
        await t.wait(900);
        await t.say(l('Pindutin ang <b>Magdagdag ng papel</b>.', 'Press <b>Add a paper</b>.'), 'info', { side: 'right' });
        await t.click('.rpos-papers-add', { after: 0 });
        await t.page.waitForSelector('#rpos_papers_form', { timeout: 10000 });
        await t.wait(900);
        await t.say(l('Kunan ng litrato ang DR, o piliin ang file. Babasahin ito ng POS sa device mo.', 'Take a photo of the DR, or choose the file. The POS reads it on your device.'), 'info', { side: 'left', ms: 1800 });
        await t.point('#rpos_papers_form [name="paper_file"]', { ms: 700 });
        await t.page.setInputFiles('#rpos_papers_form [name="paper_file"]', path.join(__dirname, '../files/DR SAMPLE Generics.jpg'));
        await t.unbox();
        await t.page.waitForSelector('[data-rpos-papers-ocr].is-done, [data-rpos-papers-ocr].is-none', { timeout: 120000 }).catch(() => {});
        await t.wait(900);
        await t.say(l('Napunan ang numero, petsa, kabuuan at supplier. Tingnan ang mga dilaw: tama ba?', 'The number, date, total and supplier are filled in. Check the amber ones: are they right?'), 'warning', { side: 'left', ms: 2400 });
        await t.point('[data-rpos-papers-ocr]', { ms: 1400 });
        await t.unbox();
        await t.say(l('Pindutin ang <b>I-save ang papel</b>.', 'Press <b>Save the paper</b>.'), 'success', { side: 'left' });
        await t.click('#rpos-dialog [data-rpos-dialog-action="submit"]', { after: 0 });
        await t.page.waitForURL(/supplier_papers\/show\//, { timeout: 15000 }).catch(() => {});
        await t.wait(1400);
        await t.say(l('Itinutugma ito sa mga receiving. Ang DR na walang receiving: delivery na hindi naipasok sa stock.', 'It is matched to the receivings. A DR with no receiving: a delivery that never reached the stock.'), 'info', { side: 'left', ms: 2400 });
        await t.end(l('Nakatago na ang DR, at nabantayan!', 'The DR is filed, and checked!'));
    },
};
