// Ang impormasyon ng shop sa bawat resibo: the name, address, contact number, logo and return policy (#146; Taglish or
// English; the owner or an admin: config). Points only: nothing is saved.
module.exports = {
    lead: { tl: 'Ang pangalan, address, contact number, logo at return policy na nasa bawat resibo.', en: 'The name, address, contact number, logo and return policy on every receipt.' },
    async run(t) {
        const l = t.l;
        await t.go('config/tab/info');
        await t.title(l('Ang impormasyon ng shop', "The shop's information"), l('Opisina · Mga setting · Impormasyon', 'Office · Configuration · Information'));
        await t.say(l('Sa <b>Mga setting</b>, ang tab na <b>Impormasyon</b>: ito ang nasa itaas ng bawat resibo.', 'In <b>Configuration</b>, the <b>Information</b> tab: it is at the top of every receipt.'), 'info', { side: 'right' });
        await t.point('[name="company"]', { ms: 1300 });
        await t.unbox();
        await t.say(l('Ang <b>pangalan ng shop</b> at ang <b>address</b> nito, gaya ng nasa BIR.', "The <b>shop's name</b> and its <b>address</b>, as the BIR has them."), 'info', { side: 'right', ms: 1800 });
        await t.point('[name="address"]', { ms: 1300 });
        await t.unbox();
        await t.say(l('Ang <b>contact number</b> ng shop.', "The shop's <b>contact number</b>."), 'info', { side: 'right' });
        await t.point('[name="phone"]', { ms: 1200 });
        await t.unbox();
        await t.say(l('Ang <b>logo</b>: lalabas ito sa resibo at sa pag-sign in.', 'The <b>logo</b>: it shows on the receipt and at sign-in.'), 'info', { side: 'right' });
        await t.point('#company_logo, [name="company_logo"]', { ms: 1300 });
        await t.unbox();
        await t.say(l('Ang <b>return policy</b>: nakasulat sa ilalim ng resibo.', 'The <b>return policy</b>: printed at the foot of the receipt.'), 'info', { side: 'right' });
        await t.point('[name="return_policy"]', { ms: 1300 });
        await t.unbox();
        await t.say(l('Kapag may binago, pindutin ang <b>I-submit</b>.', 'After a change, press <b>Submit</b>.'), 'success', { side: 'right' });
        await t.point('#submit_info', { ms: 1300 });
        await t.unbox();
        await t.end(l('Tama na ang impormasyon sa resibo!', "The receipt's information is right!"));
    },
};
