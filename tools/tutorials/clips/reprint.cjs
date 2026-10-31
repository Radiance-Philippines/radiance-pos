// Pag-print ulit ng resibo: a past sale found in Daily Sales, its receipt opened and printed again (#146; Taglish or
// English; needs Daily Sales: reports_sales)
module.exports = {
    lead: { tl: 'Hanapin ang benta sa Arawang benta at i-print ulit ang resibo.', en: 'Find the sale in Sales by day and print its receipt again.' },
    async run(t) {
        const l = t.l;
        await t.reset();
        const sale = await t.ringQuietly('Vitamin');
        const id = sale.replace(/\D/g, '');
        await t.go('sales');
        await t.title(l('Pag-print ulit ng resibo', 'Printing a receipt again'), l('Kahera · Arawang benta', 'Register · Sales by day'));
        await t.say(l('Nawala ng customer ang resibo? Buksan ang <b>Arawang benta</b>.', 'A customer lost the receipt? Open <b>Sales by day</b>.'), 'info', { side: 'left' });
        await t.click('#sales_takings_button', { after: 0 });
        await t.page.waitForURL(/sales\/manage/, { timeout: 15000 });
        await t.wait(1000);
        await t.say(l('Nakalista ang mga benta ngayong araw, pinakabago sa itaas. Maaaring hanapin ayon sa numero o customer.', 'Today\'s sales are listed, the newest first. Search by number or customer.'), 'info', { side: 'right', ms: 1800 });
        await t.type('input[name="search"]', sale, { delay: 110, after: 0 });
        await t.page.waitForFunction((n) => document.querySelectorAll('a[href$="sales/receipt/' + n + '"]').length > 0 && document.querySelectorAll('a[href*="sales/receipt/"]').length <= 2, id, { timeout: 15000 }).catch(() => {});
        await t.wait(900);
        await t.say(l('Pindutin ang <b>₱</b> sa hilera ng benta: ang resibo nito.', 'Press the <b>₱</b> on the sale\'s line: its receipt.'), 'info', { side: 'right' });
        await t.click('a[href$="sales/receipt/' + id + '"]', { after: 0 });
        await t.page.waitForURL(/sales\/receipt\//, { timeout: 15000 });
        await t.page.waitForSelector('#rpos-tut-print', { timeout: 8000 }).catch(() => {});
        await t.wait(800);
        await t.say(l('Lalabas ang parehong resibo. Pindutin ang <b>Print</b>.', 'The same receipt comes up. Press <b>Print</b>.'), 'success', { side: 'left' });
        // print after sale opens the print window by itself; else the page's own Print does
        if (!(await t.page.locator('#rpos-tut-print-go').count())) {
            await t.click('#show_print_button', { ms: 700, after: 0 });
            await t.page.waitForSelector('#rpos-tut-print-go', { timeout: 8000 }).catch(() => {});
        }
        await t.click('#rpos-tut-print-go', { ms: 1000, after: 800 });
        await t.end(l('Na-print ulit ang resibo!', 'The receipt is printed again!'));
    },
};
