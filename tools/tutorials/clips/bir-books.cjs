// Ang mga BIR book: the X-Reading per cashier, the sales books (SC, PWD, NAAC, SP), 2550Q, 2551Q, 2307 and the
// inventory list, all under Reports (#146; Taglish or English; reports). Opens one, prints nothing.
module.exports = {
    lead: { tl: 'Ang X-Reading bawat kahera, ang mga sales book ng SC/PWD/NAAC/SP, 2550Q, 2551Q, 2307 at ang listahan ng imbentaryo.', en: 'The X-Reading per cashier, the SC/PWD/NAAC/SP sales books, 2550Q, 2551Q, 2307 and the inventory list.' },
    async run(t) {
        const l = t.l;
        await t.go('reports');
        await t.title(l('Ang mga BIR book', 'The BIR books'), l('Mga report · BIR forms', 'Reports · BIR forms'));
        await t.say(l('Sa <b>Mga report</b>, nasa tile na <b>Buwis at BIR</b> ang lahat ng BIR form, handang i-print o i-export.', 'In <b>Reports</b>, every BIR form is in the <b>Taxes & BIR</b> tile, ready to print or export.'), 'info', { side: 'right', ms: 1800 });
        for (const [page, tl, en] of [
            ['x_reading', 'Ang <b>X-Reading</b>: ang benta ng bawat kahera sa shift.', "The <b>X-Reading</b>: each cashier's sales in the shift."],
            ['sales_book', 'Ang mga <b>sales book</b> ng SC, PWD, NAAC at Solo Parent.', 'The <b>sales books</b> for SC, PWD, NAAC and Solo Parent.'],
            ['vat_return', 'Ang <b>2550Q</b> (VAT) o ang <b>2551Q</b> (percentage tax), ayon sa shop.', 'The <b>2550Q</b> (VAT) or the <b>2551Q</b> (percentage tax), as the shop files.'],
            ['certificates', 'Ang <b>2307</b> mula sa mga supplier.', 'The <b>2307</b> from the suppliers.'],
            ['inventory_list', 'Ang <b>listahan ng imbentaryo</b> sa katapusan ng taon.', 'The year-end <b>inventory list</b>.'],
        ]) {
            const link = t.page.locator('a[href*="reports/bir/' + page + '"]').first();
            if (!(await link.count())) { continue; }
            await link.scrollIntoViewIfNeeded().catch(() => {});
            await t.say(l(tl, en), 'info', { side: 'right', ms: 1500 });
            await t.point(link, { ms: 1100 });
            await t.unbox();
        }
        await t.say(l('Buksan ang isa: ang mga sales book.', 'Open one: the sales books.'), 'info', { side: 'right' });
        await t.click(t.page.locator('a[href*="reports/bir/sales_book"]').first(), { after: 0 });
        await t.page.waitForURL(/reports\/bir\/sales_book/, { timeout: 15000 });
        await t.wait(1400);
        await t.say(l('Piliin ang buwan at ang book. Nasa kanan ang Print at Export.', 'Choose the month and the book. Print and Export are on the right.'), 'success', { side: 'left', ms: 1800 });
        await t.end(l('Kilala mo na ang mga BIR book!', 'Now you know the BIR books!'));
    },
};
