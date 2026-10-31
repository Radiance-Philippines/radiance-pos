// My Remittance: each person's own takings today (cash, GCash, the sales behind them), opened from the top bar
// (#146; Taglish or English; everyone)
module.exports = {
    lead: { tl: 'Ang sariling benta at pera ngayong araw, bago mag-remit.', en: 'Your own sales and money today, before you hand it over.' },
    async run(t) {
        const l = t.l;
        // a sale of today for the list (the seeded copy stops at 6 AM), before the title
        await t.ringQuietly('Paracetamol 500', '100');
        await t.go('home');
        await t.title(l('Remittance ko', 'My Remittance'), l('Ang sariling benta at pera ngayong araw', 'Your own sales and money today'));
        await t.say(l('Bago mag-remit, pindutin ang <b>Remittance ko</b> sa itaas.', 'Before you hand over the money, press <b>My Remittance</b> at the top.'), 'info', { side: 'left' });
        await t.click('a[hx-get$="home/remittance"], a[href$="home/remittance"]', { after: 0 });
        await t.page.waitForSelector('#rpos-dialog a[href*="sales/receipt/"], #rpos-dialog table', { timeout: 15000 }).catch(() => {});
        await t.wait(1200);
        await t.say(l('Makikita ang kabuuan mo ngayon: cash, GCash at iba pa. Ito ang dapat ibigay sa may-ari.', 'Your totals today: cash, GCash and the rest. This is what you hand over.'), 'info', { side: 'left', ms: 2200 });
        await t.page.mouse.wheel(0, 300);
        await t.wait(1000);
        await t.say(l('Nakalista ang bawat benta mo; pindutin ang isa para makita ang resibo.', 'Each of your sales is listed; press one to see its receipt.'), 'info', { side: 'left', ms: 1800 });
        await t.point('#rpos-dialog a[href*="sales/receipt/"]', { ms: 1400 });
        await t.unbox();
        await t.end(l('Malinaw ang remittance mo!', 'Your remittance is clear!'));
    },
};
