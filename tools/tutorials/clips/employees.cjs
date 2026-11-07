// Bagong tauhan: the name, the sign-in and language, the screens they may use (permissions) and the branch; a
// cashier sees only their own sales unless "the whole shop's sales" is ticked (#146; Taglish or English; employees)
// #199 (#220): Change or delete receivings, the owner's and admins' own permission
module.exports = {
    lead: { tl: 'Bagong tauhan: sign-in, wika, ang trabaho at branch niya.', en: 'A new employee: their sign-in, language, their job and branch.' },
    async run(t) {
        const l = t.l;
        const n = String(Date.now()).slice(-4);
        await t.go('employees');
        await t.title(l('Bagong tauhan', 'A new employee'), l('Opisina · Mga tauhan · mga pahintulot', 'Office · Employees · permissions'));
        await t.say(l('Sa <b>Mga tauhan</b>, pindutin ang <b>Bagong tauhan</b>.', 'In <b>Employees</b>, press <b>Add employee</b>.'), 'info', { side: 'left' });
        await t.click(t.page.locator('button.modal-dlg[hx-get$="employees/view"]').first(), { after: 0 });
        await t.page.waitForSelector('#rpos-dialog [name="first_name"]', { timeout: 10000 });
        await t.wait(900);
        await t.say(l('Ang pangalan at apelyido.', 'The first and last name.'), 'info', { side: 'left' });
        await t.type('#rpos-dialog [name="first_name"]', 'Rina', { delay: 90, after: 300 });
        await t.type('#rpos-dialog [name="last_name"]', 'Bautista (SAMPLE)', { delay: 70, after: 500 });
        await t.say(l('Sa tab na <b>Pag-log in</b>: ang username, password, at wika niya.', 'On the <b>Sign-in</b> tab: their username, password and language.'), 'info', { side: 'left' });
        await t.click('#rpos-dialog a[href="#employee_login_info"]', { after: 700 });
        await t.type('#rpos-dialog [name="username"]', 'rina' + n, { delay: 90, after: 300 });
        await t.type('#rpos-dialog [name="password"]', 'Sample-' + n + '-pass', { delay: 50, after: 200 });
        await t.type('#rpos-dialog [name="repeat_password"]', 'Sample-' + n + '-pass', { delay: 50, after: 600 });
        // #177: the job first, the branch once, then the plain switches (the redesigned Permissions tab)
        await t.say(l('Sa tab na <b>Mga permission</b>: piliin ang trabaho niya. Para sa kahera: <b>Kahera</b>.', 'On the <b>Permissions</b> tab: pick their job. For a cashier: <b>Cashier</b>.'), 'info', { side: 'left', ms: 1800 });
        await t.click('#rpos-dialog a[href="#employee_permission_info"]', { after: 900 });
        await t.click('#rpos-dialog label:has(input[name="perm_role"][value="cashier"])', { after: 900 });
        await t.say(l('Saang branch siya? Pindutin ang branch niya.', 'Which branch? Press their branch.'), 'info', { side: 'left' });
        const branch = t.page.locator('#rpos-dialog label.rpos-perms-chip:has(input[data-rpos-branch])').first();
        if (await branch.count() && !(await branch.locator('input').isChecked())) { await t.click(branch, { after: 900 }); }
        await t.say(l('Kusang naka-tsek ang mga switch ng trabaho; baguhin kung may idadagdag o babawasan. Ang "makita ang benta ng buong tindahan" ay para lang sa may-ari o supervisor.', 'The job ticks its switches by itself; change any they need more or less of. "See the whole shop\'s sales" is for the owner or a supervisor only.'), 'warning', { side: 'left', ms: 2400 });
        await t.point('#rpos-dialog [data-rpos-perms]', { ms: 1600 });
        await t.unbox();
        // #199, #195: changing or deleting a receiving, and approving an uploaded DR, are the owner's and admins' own
        const edit = t.page.locator('#rpos-dialog li.rpos-perms-switch:has(input[data-rpos-perm="receivings_edit"])').first();
        if (await edit.count()) {
            await t.say(l('Ang <b>Magpalit o magbura ng receiving</b> ay para sa may-ari at admin lang, maliban kung ibibigay mo.', '<b>Change or delete receivings</b> is for the owner and admins only, unless you give it.'), 'info', { side: 'left', ms: 2000 });
            await edit.scrollIntoViewIfNeeded();
            await t.point(edit, { ms: 1500 });
            await t.unbox();
        }
        await t.say(l('Pindutin ang <b>I-submit</b>. Makakapag-sign in na siya.', 'Press <b>Save</b>. They can sign in now.'), 'success', { side: 'left' });
        await t.click('#rpos-dialog [data-rpos-dialog-action="submit"]', { after: 2000 });
        await t.end(l('May bagong tauhan na ang shop!', 'The shop has a new employee!'));
    },
};
