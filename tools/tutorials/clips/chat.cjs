// Chat: a message to a co-worker, a file, and the file opened in the chat (no download needed; Taglish or English, #142)
const path = require('path');
module.exports = {
    async run(t) {
        const l = t.l;
        await t.go('home');
        await t.title(l('Chat ng team', 'The team\'s chat'), l('Mensahe at file sa loob ng POS', 'Messages and files inside the POS'));
        await t.say(l('Pindutin ang <b>Chat</b> sa itaas.', 'Press <b>Chat</b> at the top.'), 'info', { side: 'left' });
        await t.click('.rpos-chat-link', { after: 0 });
        await t.page.waitForSelector('[data-rpos-chat-new]', { timeout: 15000 });
        await t.wait(900);
        await t.say(l('Pumili ng kausap: i-type ang pangalan niya.', 'Pick who to talk to: type their name.'), 'info', { side: 'left' });
        await t.type('[data-rpos-chat-new]', 'Rosario', { delay: 120, after: 700 });
        await t.click('.rpos-chat-person:not([hidden])', { after: 0 });
        await t.page.waitForSelector('[data-rpos-chat-body]', { timeout: 15000 });
        await t.wait(900);
        await t.say(l('I-type ang mensahe, saka pindutin ang <b>Send</b>.', 'Type the message, then press <b>Send</b>.'), 'info', { side: 'left' });
        await t.type('[data-rpos-chat-body]', l('Rose, paki-check ang stock ng Ascorbic Acid bago mag-close.', 'Rose, please check the Ascorbic Acid stock before closing.'), { delay: 45, after: 400 });
        await t.click('.rpos-chat-send', { after: 1400 });
        await t.say(l('Maaari ring magpadala ng file: larawan, PDF, Excel, Word, CSV.', 'Files can be sent too: pictures, PDF, Excel, Word, CSV.'), 'info', { side: 'left' });
        await t.point('.rpos-chat-attach, label:has([data-rpos-chat-pick])', { ms: 800 });
        await t.page.setInputFiles('[data-rpos-chat-pick]', path.join(__dirname, '../files', l('Bilang ng stock (SAMPLE).csv', 'Stock count (SAMPLE).csv')));
        await t.wait(900);
        await t.click('.rpos-chat-send', { after: 0 });
        await t.page.waitForSelector('.rpos-chat-doc[data-rpos-chat-preview]', { timeout: 15000 });
        await t.wait(900);
        await t.say(l('Pindutin ang file para makita agad, kahit hindi i-download.', 'Press the file to see it at once, without downloading it.'), 'success', { side: 'left' });
        await t.click(t.page.locator('.rpos-chat-doc[data-rpos-chat-preview] .rpos-chat-doc-text').last(), { after: 0 });
        await t.page.waitForSelector('.rpos-chat-docview iframe', { timeout: 10000 });
        await t.wait(2800);
        await t.say(l('Pindutin ang <b>×</b> para bumalik sa chat.', 'Press <b>×</b> to go back to the chat.'), 'info', { side: 'left' });
        await t.click('.rpos-chat-docview .rpos-chat-viewer-x', { after: 900 });
        await t.end(l('Nakausap mo na ang team!', 'Your message is with the team!'));
    },
};
