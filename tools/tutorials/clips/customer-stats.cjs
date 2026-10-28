// Ang Stats ng customer: their sales, the total, the average, on their record (#146; Taglish or English; customers).
module.exports = {
    lead: { tl: 'Sa record ng customer: ang kanyang mga benta, kabuuan at average.', en: "On a customer's record: their sales, total and average." },
    async run(t) {
        const l = t.l;
        await t.go('customers');
        await t.title(l('Ang Stats ng customer', "A customer's Stats"), l('Mga customer · Stats', 'Customers · Stats'));
        await t.say(l('Sa <b>Mga customer</b>, buksan ang isang customer.', 'In <b>Customers</b>, open a customer.'), 'info', { side: 'left' });
        await t.click(t.page.locator('a.modal-dlg[hx-get*="customers/view/"]').first(), { after: 0 });
        await t.page.waitForSelector('#rpos-dialog [name="first_name"]', { timeout: 10000 });
        await t.wait(900);
        if (await t.page.locator('#rpos-dialog a[href="#customer_stats_info"]').count()) {
            await t.say(l('Pindutin ang tab na <b>Stats</b>.', 'Press the <b>Stats</b> tab.'), 'info', { side: 'left' });
            await t.click('#rpos-dialog a[href="#customer_stats_info"]', { after: 1000 });
            await t.say(l('Ang kabuuang binili niya, ang average bawat benta, at ang huling bili.', 'What they bought in all, the average per sale, and the last time.'), 'info', { side: 'left', ms: 2000 });
            await t.point('#rpos-dialog #customer_stats_info', { ms: 1600 });
            await t.unbox();
        }
        await t.end(l('Kilala mo na ang iyong customer!', 'Now you know your customer!'));
    },
};
