// Ang Notice Board: a notice for everyone or one branch, and who sees it (#146; Taglish or English; notices)
module.exports = {
    lead: { tl: 'Paskil sa Notice Board na makikita ng lahat sa itaas ng screen.', en: 'A notice everyone sees at the top of their screen.' },
    async run(t) {
        const l = t.l;
        await t.go('notices');
        await t.title(l('Ang Notice Board', 'The Notice Board'), l('Opisina · Paalala sa lahat', 'Office · a notice for everyone'));
        await t.say(l('Sa <b>Notice Board</b>, pindutin ang <b>Bagong notice</b>.', 'On the <b>Notice Board</b>, press <b>New Notice</b>.'), 'info', { side: 'left' });
        await t.click(t.page.locator('button.modal-dlg[hx-get$="notices/view"]').first(), { after: 0 });
        await t.page.waitForSelector('#rpos-dialog [name="title"]', { timeout: 10000 });
        await t.wait(900);
        await t.say(l('Ang pamagat at ang mensahe.', 'The title and the message.'), 'info', { side: 'left' });
        await t.type('#rpos-dialog [name="title"]', l('Inventory count sa Sabado', 'Stock count on Saturday'), { delay: 70, after: 300 });
        await t.type('#rpos-dialog [name="message"]', l('Bibilangin natin ang lahat ng gamot sa Sabado, 7 AM. Salamat!', 'We count every medicine on Saturday at 7 AM. Thank you!'), { delay: 40, after: 600 });
        await t.say(l('Piliin ang kategorya nito. Kung may ilang branch ang shop, piliin din kung para sa lahat o sa isa lang.', 'Choose its category. A shop with several branches also chooses: for everyone, or one branch.'), 'info', { side: 'left', ms: 1800 });
        await t.point('#rpos-dialog [name="category"]', { ms: 1200 });
        await t.unbox();
        await t.say(l('Pindutin ang <b>I-submit</b>. Makikita ito ng lahat sa <b>Notice</b> sa itaas.', 'Press <b>Submit</b>. Everyone sees it under <b>Notice</b> at the top.'), 'success', { side: 'left' });
        await t.click('#rpos-dialog [data-rpos-dialog-action="submit"]', { after: 2000 });
        await t.end(l('Nakapaskil na ang notice!', 'The notice is up!'));
    },
};
