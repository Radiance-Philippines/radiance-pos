// Ang resibo sa Settings: the receipt type (BIR, Default, Short, Tablet), the print box at the register, the return
// to the register after printing (#146; Taglish or English; the owner or an admin: config)
module.exports = {
    lead: { tl: 'Ang uri ng resibo, ang Print sa Kahera, at ang pagbalik pagkatapos mag-print.', en: "The receipt type, the register's Print box, and the return after printing." },
    async run(t) {
        const l = t.l;
        await t.go('office');
        await t.title(l('Ang resibo sa Settings', 'The receipt in Settings'), l('Opisina · Mga setting · Resibo', 'Office · Configuration · Receipt'));
        await t.say(l('Sa <b>Opisina</b>, buksan ang <b>Mga setting</b>.', 'In <b>Office</b>, open <b>Configuration</b>.'), 'info', { side: 'left' });
        await t.click('a[href$="/config"]', { after: 0 });
        await t.page.waitForURL(/\/config/, { timeout: 15000 });
        await t.wait(900);
        await t.say(l('Pindutin ang tab na <b>Resibo</b>.', 'Press the <b>Receipt</b> tab.'), 'info', { side: 'left' });
        await t.click('a[href$="config/tab/receipt"]', { after: 1400 });
        await t.say(l('Ang <b>Template ng resibo</b>: BIR para sa may PTU, o Default, Short, Tablet. Hindi mapipili ang BIR hangga\'t kulang ang TIN, VAT, MIN, serial at PTU.', 'The <b>Receipt Template</b>: BIR for a shop with its PTU, or Default, Short, Tablet. BIR cannot be chosen until the TIN, VAT, MIN, serial and PTU are set.'), 'info', { side: 'right', ms: 2600 });
        await t.point('[name="receipt_template"]', { ms: 1500 });
        await t.unbox();
        await t.say(l('Kung naka-check agad ang <b>Print</b> sa Kahera: laging oo, laging hindi, o tandaan ang huli.', 'Whether <b>Print</b> is ticked at the register: always, never, or as last time.'), 'info', { side: 'right', ms: 2000 });
        await t.point('[name="print_receipt_check_behaviour"]', { ms: 1400 });
        await t.unbox();
        await t.say(l('Ilang segundo bago kusang bumalik sa Kahera pagkatapos mag-print.', 'How many seconds before the screen goes back to the register after printing.'), 'info', { side: 'right', ms: 1800 });
        await t.point('[name="print_delay_autoreturn"]', { ms: 1400 });
        await t.unbox();
        await t.say(l('Kapag may binago, pindutin ang <b>I-submit</b>. Sa susunod na benta na ito makikita.', 'After a change, press <b>Submit</b>. The next sale shows it.'), 'success', { side: 'right' });
        await t.point('#submit_receipt', { ms: 1400 });
        await t.unbox();
        await t.end(l('Alam mo na ang mga setting ng resibo!', 'Now you know the receipt settings!'));
    },
};
