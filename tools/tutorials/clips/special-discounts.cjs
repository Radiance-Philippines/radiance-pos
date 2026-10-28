// Mga kategorya at special discount: which categories get the SC, PWD, NAAC and Solo Parent discount (#146; Taglish
// or English; items)
module.exports = {
    lead: { tl: 'Aling mga kategorya ang may SC, PWD, NAAC at Solo Parent discount.', en: 'Which categories get the SC, PWD, NAAC and Solo Parent discounts.' },
    async run(t) {
        const l = t.l;
        await t.go('items/categories');
        await t.title(l('Mga kategorya at special discount', 'Categories and special discounts'), l('Mga item · SC, PWD, NAAC, Solo Parent', 'Items · SC, PWD, NAAC, Solo Parent'));
        await t.say(l('Bawat kategorya ng item: aling special discount ang sakop nito.', 'Each item category: which special discounts it gets.'), 'info', { side: 'right', ms: 1800 });
        await t.say(l('Sa simula, sakop ang lahat. Ang hindi gamot o pangunahing bilihin ay dapat alisin, ayon sa batas.', 'At first every category is covered. Goods that are not medicine or basic needs should be taken off, as the law says.'), 'warning', { side: 'right', ms: 2400 });
        const first = t.page.locator('button[hx-post$="items/save_category"]').first();
        await t.point(first, { ms: 1500 });
        await t.unbox();
        await t.say(l('Pindutin ang button para buksan o isara ang discount, o <b>Cover all</b> / <b>Cover none</b> sa isang kategorya.', 'Press a button to turn a discount on or off, or <b>Cover all</b> / <b>Cover none</b> for a category.'), 'info', { side: 'right', ms: 2000 });
        await t.point(t.page.locator('button[hx-post$="items/save_category"]').filter({ hasText: 'Cover none' }).first(), { ms: 1400 });
        await t.unbox();
        await t.say(l('Kusang susundin ito ng Kahera sa bawat benta sa senior o PWD.', 'The register follows it on every senior or PWD sale.'), 'success', { side: 'right' });
        await t.end(l('Tama na ang sakop ng mga discount!', 'The discounts cover the right goods!'));
    },
};
