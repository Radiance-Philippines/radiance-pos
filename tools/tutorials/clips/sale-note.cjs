// Isang tala sa tapos nang benta: Daily Sales > the sale > its note (who and when, kept with it) (#146; Taglish or
// English; reports_sales). The sale itself never changes.
module.exports = {
    lead: { tl: 'Isang tala sa tapos nang benta: makikita kung sino at kailan. Hindi nagbabago ang benta.', en: 'A note on a completed sale: who and when are kept. The sale itself never changes.' },
    async run(t) {
        const l = t.l;
        await t.reset();
        const sale = await t.ringQuietly('Vitamin');
        const id = sale.replace(/\D/g, '');
        await t.go('sales/manage');
        await t.title(l('Tala sa isang benta', 'A note on a sale'), l('Kahera · Arawang benta', 'Register · Sales by day'));
        await t.say(l('Sa <b>Arawang benta</b>, hanapin ang benta.', 'In <b>Sales by day</b>, find the sale.'), 'info', { side: 'right' });
        await t.type('input[name="search"]', sale, { delay: 110, after: 0 });
        await t.page.waitForFunction((n) => document.querySelectorAll('a[hx-get$="sales/edit/' + n + '"]').length > 0, id, { timeout: 15000 }).catch(() => {});
        await t.wait(800);
        await t.say(l('Buksan ito.', 'Open it.'), 'info', { side: 'right' });
        await t.click('a[hx-get$="sales/edit/' + id + '"]', { after: 0 });
        await t.page.waitForSelector('#rpos-dialog #rpos-sale-note', { timeout: 10000 });
        await t.wait(900);
        await t.say(l('Hindi na nababago ang tapos nang benta, pero malalagyan ito ng <b>tala</b>.', 'A completed sale never changes, but it can have a <b>note</b>.'), 'info', { side: 'left', ms: 1800 });
        await t.type('#rpos-dialog #rpos-sale-note', l('Kinuha ng customer kinabukasan.', 'The customer picked it up the next day.'), { delay: 60, after: 500 });
        await t.say(l('Pindutin ang <b>Idagdag ang tala</b>: nakatala kung sino at kailan.', 'Press <b>Add note</b>: who and when are kept.'), 'success', { side: 'left' });
        await t.click('#rpos-dialog #rpos-sale-note-add', { after: 1600 });
        await t.end(l('May tala na ang benta!', 'The sale has its note!'));
    },
};
