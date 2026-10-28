// Bagong tauhan: the name, the sign-in and language, the screens they may use (permissions) and the branch; a
// cashier sees only their own sales unless "the whole shop's sales" is ticked (#146; Taglish or English; employees)
module.exports = {
    lead: { tl: 'Bagong tauhan: sign-in, wika, at kung aling mga screen ang magagamit niya.', en: 'A new employee: their sign-in, language and the screens they may use.' },
    async run(t) {
        const l = t.l;
        const n = String(Date.now()).slice(-4);
        await t.go('employees');
        await t.title(l('Bagong tauhan', 'A new employee'), l('Opisina · Mga tauhan · mga pahintulot', 'Office · Employees · permissions'));
        await t.say(l('Sa <b>Mga tauhan</b>, pindutin ang <b>Bagong tauhan</b>.', 'In <b>Employees</b>, press <b>New Employee</b>.'), 'info', { side: 'left' });
        await t.click(t.page.locator('button.modal-dlg[hx-get$="employees/view"]').first(), { after: 0 });
        await t.page.waitForSelector('#rpos-dialog [name="first_name"]', { timeout: 10000 });
        await t.wait(900);
        await t.say(l('Ang pangalan at apelyido.', 'The first and last name.'), 'info', { side: 'left' });
        await t.type('#rpos-dialog [name="first_name"]', 'Rina', { delay: 90, after: 300 });
        await t.type('#rpos-dialog [name="last_name"]', 'Bautista (SAMPLE)', { delay: 70, after: 500 });
        await t.say(l('Sa tab na <b>Login</b>: ang username, password, at wika niya.', 'On the <b>Login</b> tab: their username, password and language.'), 'info', { side: 'left' });
        await t.click('#rpos-dialog a[href="#employee_login_info"]', { after: 700 });
        await t.type('#rpos-dialog [name="username"]', 'rina' + n, { delay: 90, after: 300 });
        await t.type('#rpos-dialog [name="password"]', 'Sample-' + n + '-pass', { delay: 50, after: 200 });
        await t.type('#rpos-dialog [name="repeat_password"]', 'Sample-' + n + '-pass', { delay: 50, after: 600 });
        await t.say(l('Sa tab na <b>Mga pahintulot</b>: lagyan ng tsek ang mga screen na gagamitin niya. Para sa Kahera: Benta at Cash count.', 'On the <b>Permissions</b> tab: tick the screens they will use. For a cashier: Sales and Cashups.'), 'info', { side: 'left', ms: 2200 });
        await t.click('#rpos-dialog a[href="#employee_permission_info"]', { after: 900 });
        for (const id of ['sales', 'cashups']) {
            const box = t.page.locator('#rpos-dialog input[name="grants[]"][value="' + id + '"]');
            if (await box.count() && !(await box.isChecked())) { await t.click(box, { after: 600 }); }
        }
        await t.say(l('Kailangan din ang branch kung saan siya magbebenta. Ang "makita ang benta ng buong shop" ay para lang sa may-ari o supervisor.', 'They also need the branch they sell at. "See the whole shop\'s sales" is for the owner or a supervisor only.'), 'warning', { side: 'left', ms: 2400 });
        // the branch's own permission for Sales (permissions with a location), not change price or delete
        const branchId = t.value("SELECT permission_id FROM permissions WHERE module_id = 'sales' AND location_id IS NOT NULL ORDER BY location_id LIMIT 1");
        const branch = t.page.locator('#rpos-dialog input[name="grants[]"][value="' + branchId + '"]').first();
        if (await branch.count() && !(await branch.isChecked()) && !(await branch.isDisabled())) { await t.click(branch, { after: 700 }); }
        await t.say(l('Pindutin ang <b>I-submit</b>. Makakapag-sign in na siya.', 'Press <b>Submit</b>. They can sign in now.'), 'success', { side: 'left' });
        await t.click('#rpos-dialog [data-rpos-dialog-action="submit"]', { after: 2000 });
        await t.end(l('May bagong tauhan na ang shop!', 'The shop has a new employee!'));
    },
};
