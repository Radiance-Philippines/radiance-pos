// Ang mga report: Graphical, Summary, Detailed, Inventory and BIR, a range of days, the totals, print and export
// (#146; Taglish or English; reports)
module.exports = {
    lead: { tl: 'Ang mga report: benta, item, tao at bayad ayon sa mga araw, i-print o i-export.', en: 'The reports: sales, items, people and payments by day, printed or exported.' },
    async run(t) {
        const l = t.l;
        await t.go('reports');
        await t.title(l('Ang mga report', 'The reports'), l('Benta, item, tao, bayad: ayon sa araw', 'Sales, items, people, payments: by day'));
        await t.say(l('Sa <b>Mga report</b>: may graph, buod, detalye, imbentaryo, at ang mga BIR form.', 'In <b>Reports</b>: graphs, summaries, details, inventory, and the BIR forms.'), 'info', { side: 'right', ms: 2000 });
        await t.point('a[href$="reports/graphical_summary_sales"]', { ms: 900 });
        await t.point('a[href$="reports/inventory_low"]', { ms: 900 });
        await t.unbox();
        await t.say(l('Halimbawa, ang buod ng benta: pindutin ang <b>Transactions</b> sa Summary.', 'For example, the sales summary: press <b>Transactions</b> under Summary.'), 'info', { side: 'right' });
        await t.click('a[href$="reports/summary_sales"]', { after: 0 });
        await t.page.waitForURL(/reports\/summary_sales/, { timeout: 15000 });
        await t.wait(1600);
        await t.say(l('Piliin ang mga araw: ngayon, kahapon, ngayong linggo, o sariling range.', 'Choose the days: today, yesterday, this week, or a range of your own.'), 'info', { side: 'right', ms: 1800 });
        await t.click('#daterangepicker', { after: 1400 });
        const week = t.page.locator('.daterangepicker .ranges li').nth(2);
        if (await week.count()) { await t.click(week, { after: 1800 }); } else { await t.page.keyboard.press('Escape'); }
        await t.say(l('Nasa ibaba ang kabuuan ng bawat araw: benta, tubo, buwis. Ang tubo ay benta bawas ang puhunan.', 'Below, each day\'s totals: sales, profit, tax. Profit is sales less their cost.'), 'info', { side: 'right', ms: 2200 });
        await t.page.mouse.wheel(0, 400);
        await t.wait(1400);
        await t.say(l('Maaaring i-print o i-export sa Excel/CSV gamit ang mga button sa itaas ng talaan.', 'Print it, or export it to Excel/CSV, with the buttons above the table.'), 'success', { side: 'right', ms: 1800 });
        await t.end(l('Alam mo na ang mga report!', 'Now you know the reports!'));
    },
};
