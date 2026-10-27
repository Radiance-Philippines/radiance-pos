// Chat: a message to a co-worker, a file, and the file opened in the chat (no download needed)
const path = require('path');
module.exports = {
    title: ['Chat ng team', 'Mensahe at file sa loob ng POS'],
    async run(t) {
        await t.go('home');
        await t.title('Chat ng team', 'Mensahe at file sa loob ng POS');
        await t.say('Pindutin ang <b>Chat</b> sa itaas.', 'info', { side: 'left' });
        await t.click('.rpos-chat-link', { after: 0 });
        await t.page.waitForSelector('[data-rpos-chat-new]', { timeout: 15000 });
        await t.wait(900);
        await t.say('Pumili ng kausap: i-type ang pangalan niya.', 'info', { side: 'left' });
        await t.type('[data-rpos-chat-new]', 'Maria', { delay: 120, after: 700 });
        await t.click('.rpos-chat-person:not([hidden])', { after: 0 });
        await t.page.waitForSelector('[data-rpos-chat-body]', { timeout: 15000 });
        await t.wait(900);
        await t.say('I-type ang mensahe, saka pindutin ang <b>Send</b>.', 'info', { side: 'left' });
        await t.type('[data-rpos-chat-body]', 'Maria, paki-check ang stock ng Vitamin C bago mag-close.', { delay: 45, after: 400 });
        await t.click('.rpos-chat-send', { after: 1400 });
        await t.say('Maaari ring magpadala ng file: larawan, PDF, Excel, Word, CSV.', 'info', { side: 'left' });
        await t.point('.rpos-chat-attach, label:has([data-rpos-chat-pick])', { ms: 800 });
        await t.page.setInputFiles('[data-rpos-chat-pick]', path.join(__dirname, '../files/Bilang ng stock (SAMPLE).csv'));
        await t.wait(900);
        await t.click('.rpos-chat-send', { after: 0 });
        await t.page.waitForSelector('.rpos-chat-doc[data-rpos-chat-preview]', { timeout: 15000 });
        await t.wait(900);
        await t.say('Pindutin ang file para makita agad, kahit hindi i-download.', 'success', { side: 'left' });
        await t.click(t.page.locator('.rpos-chat-doc[data-rpos-chat-preview] .rpos-chat-doc-text').last(), { after: 0 });
        await t.page.waitForSelector('.rpos-chat-docview iframe', { timeout: 10000 });
        await t.wait(2800);
        await t.say('Pindutin ang <b>×</b> para bumalik sa chat.', 'info', { side: 'left' });
        await t.click('.rpos-chat-docview .rpos-chat-viewer-x', { after: 900 });
        await t.end('Nakausap mo na ang team!');
    },
};
