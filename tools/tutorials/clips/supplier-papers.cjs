// Mga papel ng supplier: a delivery's DR goes on its receiving (#205: Attach its DR from the receiving's receipt: its
// photo, the lines skipped, its number and date, attached; no stock moves), and Supplier papers keeps each supplier's
// monthly statement, matched to the receivings (#146, #220; Taglish or English; the owner or an admin). The DR photo is
// a Generics one, so the receiving is the newest hand-made one from Negros Generics Trading with no DR yet.
const path = require('path');
module.exports = {
    lead: { tl: 'Ang DR ng supplier sa sarili nitong receiving, at ang buwanang statement sa Mga papel ng supplier.', en: "The supplier's DR on its own receiving, and the monthly statement in Supplier papers." },
    async run(t) {
        const l = t.l;
        const recv = t.value("SELECT MAX(r.receiving_id) FROM receivings r JOIN suppliers s ON s.person_id = r.supplier_id WHERE s.company_name LIKE '%Generics%' AND NOT EXISTS (SELECT 1 FROM rpos_receiving_dr_links k WHERE k.receiving_id = r.receiving_id)");
        await t.go('receivings/receipt/' + recv);
        await t.title(l('Ang DR ng receiving', "A receiving's DR"), l('Receiving · I-attach ang DR nito', 'Receiving · Attach its DR'));
        await t.say(l('Ang DR ng supplier ay sa mismong receiving nito itinatago. Sa resibo ng receiving, pindutin ang <b>I-attach ang DR nito</b>.', "A supplier's DR is kept on its own receiving. On the receiving's receipt, press <b>Attach its DR</b>."), 'info', { side: 'left', ms: 1800 });
        await t.click('#rpos-recv-attach-dr', { after: 0 });
        await t.page.waitForSelector('input[name="photos[]"]', { timeout: 15000 });
        await t.wait(900);
        await t.say(l('Kunan ng litrato ang bawat pahina ng DR, o piliin ang file.', 'Take a photo of each page of the DR, or choose the file.'), 'info', { side: 'left' });
        await t.point('input[name="photos[]"]', { ms: 900 });
        await t.page.setInputFiles('input[name="photos[]"]', path.join(__dirname, '../files/DR SAMPLE Generics.jpg'));
        await t.wait(700);
        await t.unbox();
        await t.say(l('Pindutin ang <b>Susunod</b>.', 'Press <b>Next</b>.'), 'info', { side: 'left' });
        await Promise.all([t.page.waitForURL(/step=lines/, { timeout: 60000 }), t.click('button[name=go][value=next]', { after: 0 })]);
        await t.wait(1200);
        await t.say(l('Puwedeng ipabasa sa POS ang mga linya ng DR. Para ikabit lang, pindutin ang <b>Laktawan ang mga linya</b>.', 'The POS can read the DR\'s lines. To only attach it, press <b>Skip the lines</b>.'), 'info', { side: 'left', ms: 1800 });
        await Promise.all([t.page.waitForURL(/step=submit/, { timeout: 30000 }), t.click('#rpos-drafts-skip-lines', { after: 0 })]);
        await t.wait(1000);
        await t.say(l('Tingnan ang numero at petsa ng DR. Kinuha ito sa receiving.', "Check the DR's number and date. They come from the receiving."), 'warning', { side: 'left', ms: 1800 });
        await t.point('input[name=dr_no]', { ms: 900 });
        await t.point('input[name=dr_date]', { ms: 900 });
        await t.unbox();
        await t.say(l('Pindutin ang <b>I-attach</b>. Walang gagalaw na stock.', 'Press <b>Attach</b>. No stock moves.'), 'success', { side: 'left' });
        await Promise.all([t.page.waitForURL(/receivings\/receipt\//, { timeout: 60000 }), t.click('#rpos-drafts-attach', { after: 0 })]);
        await t.wait(1400);
        await t.say(l('Nakakabit na ang DR sa receiving: makikita ito ng may-ari sa resibo.', 'The DR is on the receiving now: the owner sees it on the receipt.'), 'info', { side: 'left', ms: 1600 });
        await t.point('#rpos-dr-panel', { ms: 1400 });
        await t.unbox();
        await t.say(l('Ang buwanang statement ng supplier: sa <b>Receiving</b>, sa <b>Mga papel ng supplier</b>. Itinutugma ito sa mga receiving.', "The supplier's monthly statement: in <b>Receiving</b>, under <b>Supplier papers</b>. It is matched to the receivings."), 'info', { side: 'left', ms: 2200 });
        await t.go('supplier_papers');
        await t.wait(1200);
        await t.point('.rpos-papers-add', { ms: 1400 });
        await t.unbox();
        await t.end(l('Kumpleto ang papel ng bawat delivery!', "Every delivery's papers, in place!"));
    },
};
