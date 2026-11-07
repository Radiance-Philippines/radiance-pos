// Quote o invoice mula sa Register Mode: the customer, the items, then Quote (or Invoice), printed or emailed (#146;
// Taglish or English; sales, with invoices turned on in Settings > Invoice)
module.exports = {
    lead: { tl: 'Gumawa ng quote o invoice sa Kahera: piliin ang customer at mga item, saka i-print o i-email.', en: 'Make a quote or an invoice at the register: the customer and the items, then print or email it.' },
    async run(t) {
        const l = t.l;
        await t.reset();
        const customer = t.value("SELECT p.first_name AS n FROM {customers} c JOIN {people} p ON p.person_id = c.person_id WHERE c.deleted = 0 ORDER BY p.person_id LIMIT 1".replace(/\{(\w+)\}/g, '$1'));
        await t.go('sales');
        await t.title(l('Quote o invoice', 'A quote or an invoice'), l('Kahera · Transaksyon', 'Register · Sale type'));
        await t.say(l('Sa <b>Transaksyon</b>, piliin ang <b>Quotation</b> (o Invoice).', 'In <b>Sale type</b>, choose <b>Quote</b> (or Invoice).'), 'info', { side: 'left' });
        await t.choose('#rpos-mode', 'sale_quote', { after: 1200 });
        await t.page.waitForSelector('#customer', { timeout: 10000 });
        await t.say(l('Kailangan ng quote ang customer: i-type ang pangalan at piliin.', 'A quote needs its customer: type the name and pick it.'), 'info', { side: 'left' });
        await t.page.locator('#customer').click();
        await t.page.locator('#customer').fill('');
        await t.page.locator('#customer').pressSequentially(String(customer || 'a'), { delay: 90 });
        await t.page.locator('#customer_suggestions .rpos-suggest-item').first().waitFor({ timeout: 10000 });
        await t.wait(500);
        await t.click(t.page.locator('#customer_suggestions .rpos-suggest-item').first(), { after: 1200 });
        await t.say(l('Idagdag ang mga item, gaya ng sa benta.', 'Add the items, as for a sale.'), 'info', { side: 'left' });
        await t.page.locator('#item').click();
        await t.page.locator('#item').pressSequentially('Vitamin', { delay: 90 });
        await t.page.locator('#item_suggestions .rpos-suggest-item').first().waitFor({ timeout: 10000 });
        await t.wait(500);
        await t.click(t.page.locator('#item_suggestions .rpos-suggest-item').first(), { after: 1200 });
        await t.say(l('Pindutin ang <b>Quote</b>: may sariling numero ito. Hindi pa ito benta at hindi bumabawas ng stock.', 'Press <b>Quote</b>: it gets its own number. It is not a sale yet and takes no stock.'), 'success', { side: 'left', ms: 2200 });
        await t.click('#finish_invoice_quote_button', { after: 0 });
        await t.page.waitForURL((u) => !/\/sales$/.test(u.pathname), { timeout: 15000 }).catch(() => {});
        await t.page.waitForSelector('#rpos-tut-print-go', { timeout: 6000 }).catch(() => {});
        await t.wait(1200);
        await t.say(l('I-print ito o i-email sa customer. Pagbili niya, mabubuksan ito ng kahit sinong kahera sa <b>Naka-hold</b> at magagawang benta.', 'Print it or email it to the customer. When they buy, any cashier can open it in <b>On hold</b> and make it a sale.'), 'info', { side: 'left', ms: 2400 });
        if (await t.page.locator('#rpos-tut-print-go').count()) {
            await t.click('#rpos-tut-print-go', { ms: 900, after: 800 });
        }
        await t.reset();
        await t.end(l('Handa na ang quote!', 'The quote is ready!'));
    },
};
