// The BIR forms and closing the day (Z-Reading): where they are, the day's Z, Close the day (Taglish or English, #142)
module.exports = {
    async run(t) {
        const l = t.l;
        await t.go('reports');
        await t.title(l('BIR forms at Z-Reading', 'The BIR forms and the Z-Reading'), l('Mga report · pagsara ng araw', 'Reports · closing the day'));
        await t.say(l('Sa <b>Mga report</b>, nasa tile na <b>Buwis at BIR</b> ang lahat ng BIR form: sales summary, sales books, X at Z-Reading, 2550Q, 2307.', 'In <b>Reports</b>, every BIR form is in the <b>Taxes & BIR</b> tile: the sales summary, the sales books, the X and Z-Readings, 2550Q, 2307.'), 'info', { side: 'right', ms: 2400 });
        await t.point('a[href$="reports/bir/sales_summary"]', { ms: 900 });
        await t.point('a[href$="reports/bir/certificates"]', { ms: 900 });
        await t.unbox();
        await t.say(l('Sa dulo ng araw, buksan ang <b>Z-Reading (pagsara ng araw)</b>.', 'At the end of the day, open the <b>Z-Reading (end of day)</b>.'), 'info', { side: 'right' });
        await t.click('a[href$="reports/bir/z_reading"]', { after: 0 });
        await t.page.waitForURL(/reports\/bir\/z_reading/, { timeout: 15000 });
        await t.wait(1400);
        await t.say(l('Ito ang Z-Reading ng machine mula sa huling Z: ang benta, ang VAT, ang mga discount.', 'This is the machine\'s Z-Reading since the last Z: the sales, the VAT, the discounts.'), 'info', { side: 'right', ms: 2200 });
        await t.page.mouse.wheel(0, 500);
        await t.wait(1200);
        await t.say(l('I-print ito para sa BIR, saka pindutin ang <b>Isara ang araw</b>.', 'Print it for the BIR, then press <b>Close the day</b>.'), 'info', { side: 'right' });
        await t.click('button[data-rpos-bir-close]', { after: 2600 });
        await t.say(l('Naisara ang araw: tumaas ang Z-counter, at bukas magsisimula ang bagong Z.', 'The day is closed: the Z-counter went up, and a new Z starts tomorrow.'), 'success', { side: 'right', ms: 2200 });
        await t.end(l('Sarado na ang araw para sa BIR!', 'The day is closed for the BIR!'));
    },
};
