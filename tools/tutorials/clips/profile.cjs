// Ang iyong profile: your own language and your password, from your name at the top (#146; Taglish or English;
// everyone)
module.exports = {
    lead: { tl: 'Ang sariling wika at password.', en: 'Your own language and password.' },
    async run(t) {
        const l = t.l;
        await t.go('home');
        await t.title(l('Ang iyong profile', 'Your profile'), l('Wika at password', 'Language and password'));
        await t.say(l('Pindutin ang iyong pangalan sa itaas.', 'Press your name at the top.'), 'info', { side: 'left' });
        await t.click('a[hx-get$="home/profile"], a[href$="home/profile"], button[hx-get$="home/profile"]', { after: 0 });
        await t.page.waitForSelector('#rpos-dialog #current_password', { timeout: 15000 });
        await t.wait(1000);
        await t.say(l('Dito pipiliin ang sariling wika: English o Taglish. Ikaw lang ang maaapektuhan.', 'Choose your own language here: English or Taglish. It changes only your screens.'), 'info', { side: 'left', ms: 1800 });
        const lang = t.page.locator('#rpos-dialog select').first();
        if (await lang.count()) { await t.point(lang, { ms: 1300 }); await t.unbox(); }
        await t.say(l('Para palitan ang password: ang dati, saka ang bago nang dalawang beses.', 'To change your password: the old one, then the new one twice.'), 'info', { side: 'left' });
        await t.point('#rpos-dialog #current_password', { ms: 800 });
        await t.point('#rpos-dialog #password', { ms: 800 });
        await t.point('#rpos-dialog #repeat_password', { ms: 800 });
        await t.unbox();
        await t.say(l('Pindutin ang <b>I-submit</b>. Huwag ibahagi ang password kahit kanino.', 'Press <b>Submit</b>. Never share your password.'), 'success', { side: 'left' });
        await t.point('#rpos-dialog #submit', { ms: 1200 });
        await t.unbox();
        await t.end(l('Sa iyo ang iyong account!', 'Your account is yours!'));
    },
};
