// Ang talaan ng gawain (activity log): who did what and when, by person and kind, printed or exported for the BIR
// (#146; Taglish or English; the owner or an admin)
module.exports = {
    lead: { tl: 'Sino ang gumawa ng ano at kailan, para sa may-ari at sa BIR.', en: 'Who did what and when, for the owner and the BIR.' },
    async run(t) {
        const l = t.l;
        await t.go('activity_log');
        await t.title(l('Ang talaan ng gawain', 'The activity log'), l('Sino ang gumawa, ano, kailan', 'Who did what, and when'));
        await t.say(l('Nakatala dito ang bawat mahalagang gawain: pag-sign in, benta at void, pagbago ng presyo, settings.', 'Every important action is kept here: signing in, sales and voids, price changes, settings.'), 'info', { side: 'right', ms: 2200 });
        await t.say(l('Piliin ang mga araw, ang tao, o ang uri ng gawain.', 'Choose the days, the person, or the kind of action.'), 'info', { side: 'right' });
        await t.point('#daterangepicker', { ms: 900 });
        await t.point('#rpos-activity-person', { ms: 900 });
        await t.point('#rpos-activity-group', { ms: 900 });
        await t.unbox();
        await t.say(l('Maaari ring hanapin: isang numero ng resibo, isang item.', 'Or search it: a receipt\'s number, an item.'), 'info', { side: 'right' });
        await t.type('input[name="search"]', 'POS', { delay: 140, after: 1500 });
        await t.say(l('Para sa BIR o sa sariling tala: <b>Print</b> o <b>CSV</b>.', 'For the BIR or your own records: <b>Print</b> or <b>CSV</b>.'), 'success', { side: 'right' });
        await t.point('#rpos-activity-print', { ms: 900 });
        await t.point('#rpos-activity-csv', { ms: 900 });
        await t.unbox();
        await t.end(l('Alam mo na kung sino ang gumawa ng ano!', 'Now you know who did what!'));
    },
};
