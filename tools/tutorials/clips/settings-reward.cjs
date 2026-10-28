// Customer rewards: turned on, the packages and their points (#146; Taglish or English; config). Points only.
module.exports = {
    lead: { tl: 'Ang mga reward ng customer: ang mga package at ang kanilang puntos.', en: 'Customer rewards: the packages and their points.' },
    async run(t) {
        const l = t.l;
        await t.go('config/tab/reward');
        await t.title(l('Mga reward ng customer', 'Customer rewards'), l('Opisina · Mga setting · Reward', 'Office · Configuration · Rewards'));
        await t.say(l('Sa tab na <b>Reward</b>, i-check ito para magkaroon ng puntos ang mga customer sa bawat benta.', 'On the <b>Rewards</b> tab, tick it so customers earn points on each sale.'), 'info', { side: 'right', ms: 1800 });
        await t.point('input[type="checkbox"][name="customer_reward_enable"]', { ms: 1300 });
        await t.unbox();
        await t.say(l('Ang mga <b>package</b>: ang pangalan at ilang porsiyento ng benta ang nagiging puntos.', 'The <b>packages</b>: a name and what percent of a sale becomes points.'), 'info', { side: 'right', ms: 2000 });
        await t.point('#config_wrapper table, .rpos-reward-rows, [name^="reward_points"]', { ms: 1500 });
        await t.unbox();
        await t.say(l('Sa record ng customer, piliin ang kanyang package. Maibabayad ang puntos sa Kahera.', "On the customer's record, choose their package. Points pay at the register."), 'info', { side: 'right', ms: 2000 });
        await t.say(l('Pindutin ang <b>I-submit</b>.', 'Press <b>Submit</b>.'), 'success', { side: 'right' });
        await t.point('#submit_reward', { ms: 1300 });
        await t.unbox();
        await t.end(l('Alam mo na ang mga reward!', 'Now you know the rewards!'));
    },
};
