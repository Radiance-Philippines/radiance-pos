// Ang panimulang cash: Settings > General > count the opening cash before selling, the usual opening cash; the
// register's card that asks for it (#146; Taglish or English; config)
// #212 (#220): GCash / e-wallets optional, their own tab, off by default
module.exports = {
    lead: { tl: 'Hingin ang panimulang cash bago ang unang benta ng bawat shift.', en: "Ask for the opening cash before each shift's first sale." },
    async run(t) {
        const l = t.l;
        await t.reset();
        await t.go('config/tab/general');
        await t.title(l('Ang panimulang cash', 'The opening cash'), l('Mga setting · Pangkalahatan · Cash count', 'Settings · General · Cash count'));
        await t.say(l('Sa <b>Mga setting</b>, tab na <b>Pangkalahatan</b>, hanapin ang <b>Cash count</b>.', 'In <b>Settings</b>, the <b>General</b> tab, find <b>Cash count</b>.'), 'info', { side: 'right' });
        const box = t.page.locator('input[type="checkbox"][name="rpos_cash_open_required"]').first();
        await box.scrollIntoViewIfNeeded();
        await t.wait(600);
        await t.say(l('Lagyan ng tsek ang <b>Bilangin ang panimulang cash bago magbenta</b>.', 'Tick <b>Count the opening cash before selling</b>.'), 'info', { side: 'right' });
        if (!(await box.isChecked())) { await t.click(box, { after: 700 }); } else { await t.point(box, { ms: 900 }); await t.unbox(); }
        await t.say(l('Ilagay ang <b>karaniwang panimulang cash</b>: ang iniiwan sa drawer para sa sukli.', 'Type the <b>usual opening cash</b>: what stays in the drawer for change.'), 'info', { side: 'right' });
        const amount = await t.point('[name="rpos_cash_open_default"]', { ms: 300 });
        await amount.fill('');
        await amount.pressSequentially('1000', { delay: 150 });
        await t.unbox();
        await t.say(l('Pindutin ang <b>I-submit</b>.', 'Press <b>Save</b>.'), 'info', { side: 'right' });
        await t.click(t.page.locator('#general_tab [type="submit"]').first(), { after: 1800 });
        await t.say(l('Ngayon, sa simula ng bawat shift, hihingin muna ng Kahera ang panimulang cash bago ang unang benta.', 'Now, at the start of every shift, the register asks for the opening cash before the first sale.'), 'success', { side: 'left', ms: 2000 });
        // #212: GCash and other e-wallets are their own tab, optional and off until the owner turns them on
        const wallets = t.page.locator('a[href$="config/tab/ewallets"]').first();
        if (await wallets.count()) {
            await t.say(l('Ang GCash at ibang e-wallet ay hindi sapilitan: nasa sariling tab na <b>Mga e-wallet</b>, naka-off hangga\'t hindi mo binubuksan.', 'GCash and other e-wallets are optional: their own <b>E-wallets</b> tab, off until you turn them on.'), 'info', { side: 'right', ms: 2000 });
            await t.point(wallets, { ms: 1500 });
            await t.unbox();
        }
        await t.go('sales');
        await t.wait(1600);
        await t.end(l('May panimulang cash na ang bawat shift!', 'Every shift starts from its opening cash!'));
        // after the end card (not in the video): the tutorial shop back as it was, for the other clips
        await t.go('config/tab/general');
        const again = t.page.locator('input[type="checkbox"][name="rpos_cash_open_required"]').first();
        if (await again.isChecked()) { await again.click(); await t.page.locator('#general_tab [type="submit"]').first().click(); await t.wait(1500); }
    },
};
