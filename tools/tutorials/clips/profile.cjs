// Ang iyong profile: your own language, your own Sales register view (#188), your own phone (My phone, #194) and your
// password, from your name at the top (#146, #220; Taglish or English; everyone)
module.exports = {
    lead: { tl: 'Ang sariling wika, itsura ng Kahera, phone at password.', en: 'Your own language, register view, phone and password.' },
    async run(t) {
        const l = t.l;
        await t.go('home');
        await t.title(l('Ang iyong profile', 'Your profile'), l('Wika, itsura ng Kahera, password', 'Language, register view, password'));
        await t.say(l('Pindutin ang iyong pangalan sa itaas.', 'Press your name at the top.'), 'info', { side: 'left' });
        await t.click('a[hx-get$="home/profile"], a[href$="home/profile"], button[hx-get$="home/profile"]', { after: 0 });
        await t.page.waitForSelector('#rpos-dialog #current_password', { timeout: 15000 });
        await t.wait(1000);
        await t.say(l('Dito pipiliin ang sariling wika: English o Taglish. Ikaw lang ang maaapektuhan.', 'Choose your own language here: English or Taglish. It changes only your screens.'), 'info', { side: 'left', ms: 1800 });
        await t.point('#rpos-dialog ul[aria-labelledby="profile_language_label"]', { ms: 1300 });
        await t.unbox();
        const view = t.page.locator('#rpos-dialog #rpos-profile-register');
        if (await view.count()) {
            await t.say(l('Dito rin ang <b>Itsura ng Kahera</b> mo: <b>Listahan</b> o <b>Mga tile</b>. Para sa iyo lang ito.', 'Your own <b>Sales register view</b> is here too: <b>List</b> or <b>Tiles</b>. It is only for you.'), 'info', { side: 'left', ms: 1800 });
            await t.point(view, { ms: 1500 });
            await t.unbox();
        }
        // #194: My phone, the person's own phone linked with Radiance Kasama; Kasama retired (#344): no new phone links
        const phone = t.page.locator('#rpos-dialog #rpos-profile-phone');
        if (await phone.count()) {
            await phone.scrollIntoViewIfNeeded().catch(() => {});
            await t.say(l('Sa bahaging <b>Ang phone ko</b> makikita ang phone na na-link mo dati. Papalitan na ng Radiance POS app para sa Android ang Radiance Kasama, kaya wala munang bagong phone na mali-link.', '<b>My phone</b> shows the phone you linked before. Radiance Kasama is being replaced by the Radiance POS app for Android, so no new phone links for now.'), 'info', { side: 'left', ms: 2400 });
            await t.point(phone, { ms: 1500 });
            await t.unbox();
        }
        await t.say(l('Para palitan ang password: ang dati, saka ang bago nang dalawang beses.', 'To change your password: the old one, then the new one twice.'), 'info', { side: 'left' });
        await t.point('#rpos-dialog #current_password', { ms: 800 });
        await t.point('#rpos-dialog #password', { ms: 800 });
        await t.point('#rpos-dialog #repeat_password', { ms: 800 });
        await t.unbox();
        await t.say(l('Pindutin ang <b>I-submit</b>. Huwag ibahagi ang password kahit kanino.', 'Press <b>Save</b>. Never share your password.'), 'success', { side: 'left' });
        await t.point('#rpos-dialog #submit', { ms: 1200 });
        await t.unbox();
        await t.end(l('Sa iyo ang iyong account!', 'Your account is yours!'));
    },
};
