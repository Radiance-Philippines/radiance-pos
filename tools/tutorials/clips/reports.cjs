// Ang mga report (#146, #187): by subject, each report once with Graph / Table / Detail, Find a report; a range of
// days, the totals, print and export (Taglish or English; reports)
// #211 (#220): After expenses under Profit
module.exports = {
    lead: { tl: 'Ang mga report ayon sa paksa: benta, item at stock, tao, perang lumabas, buwis at BIR; ayon sa araw, i-print o i-export.', en: 'The reports by subject: sales, items and stock, people, money out, taxes and BIR; by day, printed or exported.' },
    async run(t) {
        const l = t.l;
        await t.go('reports');
        await t.title(l('Ang mga report', 'The reports'), l('Ayon sa paksa: Graph, Talaan, Detalye', 'By subject: Graph, Table, Detail'));
        // #187: a tile per subject, each report once with its views, Find a report
        await t.say(l('Sa <b>Mga report</b>, may tile ang bawat paksa: Benta, Mga item at stock, Mga tao, Perang lumabas, Buwis at BIR.', 'In <b>Reports</b>, each subject has its tile: Sales, Items & stock, People, Money out, Taxes & BIR.'), 'info', { side: 'right', ms: 2200 });
        await t.point('.rpos-rx-grid', { ms: 1500 });
        await t.unbox();
        await t.say(l('Hindi makita ang report? I-type ang pangalan nito sa <b>Hanapin ang report</b>.', "Can't see a report? Type its name in <b>Find a report</b>."), 'info', { side: 'right' });
        await t.type('#rpos-reports-find', 'stock', { delay: 140, after: 1500 });
        await t.click('[data-rpos-rx-clear]', { after: 900 });
        await t.say(l('Bawat report: <b>Graph</b>, <b>Talaan</b> o <b>Detalye</b>. Halimbawa, ang buod ng benta: pindutin ang <b>Talaan</b> sa hilera ng <b>Mga transaksyon</b>.', 'Each report: <b>Graph</b>, <b>Table</b> or <b>Detail</b>. For example, the sales summary: press <b>Table</b> on the Sales row.'), 'info', { side: 'right', ms: 2200 });
        await t.click('a.rpos-rx-chip[href$="reports/summary_sales"]', { after: 0 });
        await t.page.waitForURL(/reports\/summary_sales/, { timeout: 15000 });
        await t.wait(1600);
        await t.say(l('Sa tabi ng pamagat, lumipat sa Graph, Talaan o Detalye.', 'Beside the title, switch between Graph, Table and Detail.'), 'info', { side: 'right' });
        await t.point('.rpos-rx-views', { ms: 1300 });
        await t.unbox();
        await t.say(l('Piliin ang mga araw: ngayon, kahapon, ang huling 7 araw, o sariling range.', 'Choose the days: today, yesterday, the last 7 days, or a range of your own.'), 'info', { side: 'right', ms: 1800 });
        await t.click('#daterangepicker', { after: 1400 });
        const week = t.page.locator('.daterangepicker .ranges li').filter({ hasText: /Huling 7|last 7/i }).first();
        if (await week.count()) { await t.click(week, { after: 1800 }); } else { await t.page.keyboard.press('Escape'); }
        await t.say(l('Nasa ibaba ang kabuuan ng bawat araw: benta, tubo, buwis. Ang tubo ay benta bawas ang puhunan.', 'Below, each day\'s totals: sales, profit, tax. Profit is sales less their cost.'), 'info', { side: 'right', ms: 2200 });
        await t.page.mouse.wheel(0, 400);
        await t.wait(1400);
        // #211: After expenses under Profit, a guide like After tax
        const after = t.page.locator('.rpos-after-expenses').first();
        if (await after.count()) {
            await t.say(l('Sa ilalim ng Tubo, ang <b>Pagkatapos ng gastos</b>: ang tubo bawas ang mga gastos sa mga araw na ito. Gabay lang ito.', 'Under Profit, <b>After expenses</b>: the profit less the expenses of these days. It is only a guide.'), 'info', { side: 'right', ms: 2200 });
            await t.point(after, { ms: 1500 });
            await t.unbox();
        }
        await t.say(l('Maaaring i-print o i-export sa Excel/CSV gamit ang mga button sa itaas ng talaan.', 'Print it, or export it to Excel/CSV, with the buttons above the table.'), 'success', { side: 'right', ms: 1800 });
        await t.end(l('Alam mo na ang mga report!', 'Now you know the reports!'));
    },
};
