// The BIR forms and closing the day (Z-Reading): where they are, the day's Z, Close the day
module.exports = {
    title: ['BIR forms at Z-Reading', 'Mga report · pagsara ng araw'],
    async run(t) {
        await t.go('reports');
        await t.title('BIR forms at Z-Reading', 'Mga report · pagsara ng araw');
        await t.say('Nasa <b>Mga report</b> ang lahat ng BIR form: sales summary, sales books, X at Z-Reading, 2550Q, 2307.', 'info', { side: 'right', ms: 2400 });
        await t.point('a[href$="reports/bir/sales_summary"]', { ms: 900 });
        await t.point('a[href$="reports/bir/certificates"]', { ms: 900 });
        await t.unbox();
        await t.say('Sa dulo ng araw, buksan ang <b>Z-Reading (pagsara ng araw)</b>.', 'info', { side: 'right' });
        await t.click('a[href$="reports/bir/z_reading"]', { after: 0 });
        await t.page.waitForURL(/reports\/bir\/z_reading/, { timeout: 15000 });
        await t.wait(1400);
        await t.say('Ito ang Z-Reading ng machine mula sa huling Z: ang benta, ang VAT, ang mga discount.', 'info', { side: 'right', ms: 2200 });
        await t.page.mouse.wheel(0, 500);
        await t.wait(1200);
        await t.say('I-print ito para sa BIR, saka pindutin ang <b>Isara ang araw</b>.', 'info', { side: 'right' });
        await t.click('button[data-rpos-bir-close]', { after: 2600 });
        await t.say('Naisara ang araw: tumaas ang Z-counter, at bukas magsisimula ang bagong Z.', 'success', { side: 'right', ms: 2200 });
        await t.end('Sarado na ang araw para sa BIR!');
    },
};
