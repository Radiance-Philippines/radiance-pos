// Bagong tauhan, step by step (#253): the name, the sign-in and language, the job and the branch, then the review. Recorded
// as the shop's owner: the job decides what the person may do, and only Radiance changes single permissions (#275;
// owner's dialog: "Role on add only"), so there are no switch steps (#146; Taglish or English; employees)
module.exports = {
    lead: { tl: 'Bagong tauhan: sign-in, wika, ang trabaho at branch niya.', en: 'A new employee: their sign-in, language, their job and branch.' },
    async run(t) {
        const l = t.l;
        const n = String(Date.now()).slice(-4);
        const step = (name) => t.page.waitForSelector('#rpos-dialog [data-rpos-wiz-step="' + name + '"]:not([hidden])', { timeout: 15000 });
        const next = async (name) => {
            await t.click('#rpos-dialog [data-rpos-dialog-action="next"]', { after: 0 });
            await step(name);
            await t.wait(700);
        };
        await t.go('employees');
        await t.title(l('Bagong tauhan', 'A new employee'), l('Opisina · Mga tauhan · trabaho at branch', 'Office · Employees · job and branch'));
        await t.say(l('Sa <b>Mga tauhan</b>, pindutin ang <b>Bagong tauhan</b>.', 'In <b>Employees</b>, press <b>Add employee</b>.'), 'info', { side: 'left' });
        await t.click(t.page.locator('button.modal-dlg[hx-get$="employees/view"]').first(), { after: 0 });
        await t.page.waitForSelector('#rpos-dialog [name="first_name"]', { timeout: 10000 });
        await t.wait(900);
        await t.say(l('Hakbang-hakbang ito. Una, ang pangalan at apelyido.', 'It goes step by step. First, the first and last name.'), 'info', { side: 'left' });
        await t.type('#rpos-dialog [name="first_name"]', 'Rina', { delay: 90, after: 300 });
        await t.type('#rpos-dialog [name="last_name"]', 'Bautista (SAMPLE)', { delay: 70, after: 500 });
        await t.say(l('Pindutin ang <b>Susunod</b>. Ang username, password, at wika niya.', 'Press <b>Next</b>. Their username, password and language.'), 'info', { side: 'left' });
        await next('signin');
        await t.type('#rpos-dialog [name="username"]', 'rina' + n, { delay: 90, after: 300 });
        await t.type('#rpos-dialog [name="password"]', 'Sample-' + n + '-pass', { delay: 50, after: 200 });
        await t.type('#rpos-dialog [name="repeat_password"]', 'Sample-' + n + '-pass', { delay: 50, after: 600 });
        await t.say(l('<b>Susunod</b>: piliin ang trabaho niya. Para sa kahera: <b>Kahera</b>.', '<b>Next</b>: pick their job. For a cashier: <b>Cashier</b>.'), 'info', { side: 'left', ms: 1800 });
        await next('job');
        await t.click('#rpos-dialog label:has(input[name="perm_role"][value="cashier"])', { after: 900 });
        await t.say(l('Saang branch siya? Pindutin ang branch niya.', 'Which branch? Press their branch.'), 'info', { side: 'left' });
        const branch = t.page.locator('#rpos-dialog label.rpos-perms-chip:has(input[data-rpos-branch])').first();
        if (await branch.count() && !(await branch.locator('input').isChecked())) { await t.click(branch, { after: 900 }); }
        await t.say(l('Ang trabaho ang nagpapasya kung ano ang kaya niyang gawin. Ang Radiance lang ang nagbabago ng mga permission isa-isa.', 'The job decides what they may do. Only Radiance changes single permissions.'), 'warning', { side: 'left', ms: 2200 });
        await t.point('#rpos-dialog .rpos-perms-roles', { ms: 1400 });
        await t.unbox();
        await t.say(l('<b>Susunod</b>: tingnan ang lahat bago i-save.', '<b>Next</b>: check it all before saving.'), 'info', { side: 'left' });
        await next('review');
        await t.point('#rpos-dialog [data-rpos-wiz-review]', { ms: 1600 });
        await t.unbox();
        await t.say(l('Pindutin ang <b>I-save ang tauhan</b>. Makakapag-sign in na siya.', 'Press <b>Save employee</b>. They can sign in now.'), 'success', { side: 'left' });
        await t.click('#rpos-dialog [data-rpos-dialog-action="submit"]', { after: 2000 });
        await t.end(l('May bagong tauhan na ang shop!', 'The shop has a new employee!'));
    },
};
