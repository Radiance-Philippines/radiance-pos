// Ang bayad at pag-round off: Settings > Localization > the register's payment buttons (Cash / GCash), cash rounding
// (#146; Taglish or English; config)
module.exports = {
    lead: { tl: 'Ang mga button ng bayad sa Kahera at ang pag-round off ng cash.', en: "The register's payment buttons and cash rounding." },
    async run(t) {
        const l = t.l;
        await t.go('config/tab/locale');
        await t.title(l('Paraan ng bayad at round off', 'Payments and rounding'), l('Mga setting · Wika at rehiyon', 'Configuration · Localization'));
        await t.say(l('Sa <b>Mga setting</b>, tab na <b>Wika at rehiyon</b>.', 'In <b>Configuration</b>, the <b>Localization</b> tab.'), 'info', { side: 'right' });
        await t.say(l('Ang <b>Pagkakasunod ng mga paraan ng bayad</b>: kung aling mga button ang nasa Kahera. Ang Cash / GCash ay walang card.', 'The <b>Payment Options Order</b>: which buttons the register shows. Cash / GCash has no cards.'), 'info', { side: 'right', ms: 2400 });
        await t.point('[name="payment_options_order"]', { ms: 1600 });
        await t.unbox();
        await t.say(l('Ang <b>Pag-round off ng cash</b>: kung paano binibilog ang babayaran sa cash.', 'The <b>Cash Rounding</b>: how a cash total is rounded.'), 'info', { side: 'right', ms: 1800 });
        await t.point('[name="cash_rounding_code"]', { ms: 1600 });
        await t.unbox();
        await t.say(l('Kapag may binago, pindutin ang <b>I-submit</b>.', 'After a change, press <b>Submit</b>.'), 'success', { side: 'right' });
        await t.point(t.page.locator('#locale_tab input[type="submit"]').first(), { ms: 1400 });
        await t.unbox();
        await t.end(l('Tama na ang bayad sa Kahera!', 'The register takes the right payments!'));
    },
};
