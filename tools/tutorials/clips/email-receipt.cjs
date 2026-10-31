// Resibo sa email: a customer's sale (rung before the title), found in Daily Sales, its receipt sent by email (on the
// tutorial shop the mail is written to a file, never sent: RPOS_MAIL_CAPTURE) (#146; Taglish or English; sales,
// Daily Sales)
module.exports = {
    lead: { tl: 'Ipadala ang resibo sa email ng customer.', en: "Send the receipt to the customer's email." },
    async run(t) {
        const l = t.l;
        const page = t.page;
        await t.reset();
        const customer = t.value("SELECT p.first_name || ' ' || p.last_name AS n FROM customers c JOIN people p ON p.person_id = c.person_id WHERE c.deleted = 0 AND COALESCE(p.email, '') <> '' ORDER BY p.person_id DESC LIMIT 1");
        if (!customer) { throw new Error('the tutorial shop has no customer with an email (record customers-import first)'); }
        // before the title: the customer's sale
        await t.go('sales');
        await page.locator('#customer').click();
        await page.locator('#customer').fill('');
        await page.locator('#customer').pressSequentially(String(customer).split(' ')[0], { delay: 40 });
        await page.locator('#customer_suggestions .rpos-suggest-item').filter({ hasText: String(customer).split(' (')[0] }).first().click({ timeout: 10000 });
        await page.waitForTimeout(800);
        await page.locator('#item').click();
        await page.locator('#item').pressSequentially('Vitamin', { delay: 40 });
        await page.locator('#item_suggestions .rpos-suggest-item').first().click({ timeout: 10000 });
        await page.waitForSelector('#register .rpos-stepper', { timeout: 10000 });
        await page.locator('#amount_tendered').fill('');
        await page.locator('#amount_tendered').pressSequentially('100', { delay: 40 });
        await page.click('#add_payment_button');
        await page.waitForSelector('#finish_sale_button:not([disabled])', { timeout: 10000 });
        await page.click('#finish_sale_button');
        await page.waitForURL(/sales\/receipt\//, { timeout: 15000 });
        await page.waitForSelector('#rpos-tut-print-go', { timeout: 8000 }).catch(() => {});
        await page.click('#rpos-tut-print-go').catch(() => {});
        await page.waitForURL(/\/sales$/, { timeout: 15000 }).catch(() => {});
        const sale = t.newestSale();
        const id = sale.replace(/\D/g, '');
        await t.go('sales/manage');
        await t.title(l('Resibo sa email', 'A receipt by email'), l('Kahera · Arawang benta', 'Register · Sales by day'));
        await t.say(l('Gusto ng customer ang resibo sa email? Sa <b>Arawang benta</b>, hanapin ang benta.', 'The customer wants the receipt by email? In <b>Sales by day</b>, find the sale.'), 'info', { side: 'right', ms: 1800 });
        await t.type('input[name="search"]', sale, { delay: 110, after: 0 });
        await page.waitForFunction((n) => document.querySelectorAll('a[href$="sales/receipt/' + n + '"]').length > 0, id, { timeout: 15000 }).catch(() => {});
        await t.wait(800);
        await t.say(l('Pindutin ang <b>Ipakita ang resibo</b> sa hilera nito.', 'Press <b>Show the receipt</b> on its line.'), 'info', { side: 'right' });
        await t.click('a[href$="sales/receipt/' + id + '"]', { after: 0 });
        await page.waitForURL(/sales\/receipt\//, { timeout: 15000 });
        await page.waitForSelector('#show_email_button', { timeout: 8000 });
        await t.wait(900);
        await t.say(l('Pindutin ang <b>Ipadala ang resibo</b>: pupunta ito sa email ng customer.', "Press <b>Email the receipt</b>: it goes to the customer's email."), 'success', { side: 'left', ms: 1800 });
        await t.click('#show_email_button', { after: 2400 });
        await t.end(l('Naipadala ang resibo!', 'The receipt is sent!'));
    },
};
