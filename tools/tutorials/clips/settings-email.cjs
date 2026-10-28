// Email: how the shop sends receipts and supplier orders (#146; Taglish or English; config). Points only.
module.exports = {
    lead: { tl: 'Paano nagpapadala ang shop ng resibo at order sa supplier sa email.', en: 'How the shop emails receipts and supplier orders.' },
    async run(t) {
        const l = t.l;
        await t.go('config/tab/email');
        await t.title(l('Email ng shop', "The shop's email"), l('Opisina · Mga setting · Email', 'Office · Configuration · Email'));
        await t.say(l('Sa tab na <b>Email</b>: dito dumadaan ang resibo sa email at ang order sa supplier.', 'On the <b>Email</b> tab: receipts by email and supplier orders go out from here.'), 'info', { side: 'right', ms: 1800 });
        await t.point('[name="protocol"]', { ms: 1300 });
        await t.unbox();
        await t.say(l('Sa <b>SMTP</b>, ilagay ang server ng email, ang port, ang user at password mula sa email provider.', 'For <b>SMTP</b>, put the mail server, its port, the user and password from the email provider.'), 'info', { side: 'right', ms: 2200 });
        await t.point('[name="smtp_host"]', { ms: 1300 });
        await t.unbox();
        await t.say(l('Hindi alam? Magtanong sa Radiance support: tutulungan ka namin.', "Not sure? Ask Radiance support: we'll help."), 'info', { side: 'right', ms: 1600 });
        await t.say(l('Pindutin ang <b>I-submit</b>.', 'Press <b>Submit</b>.'), 'success', { side: 'right' });
        await t.point('#submit_email', { ms: 1300 });
        await t.unbox();
        await t.end(l('Handa na ang email ng shop!', "The shop's email is ready!"));
    },
};
