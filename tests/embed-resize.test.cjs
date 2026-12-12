const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const requests = [];
const frame = (id) => ({
  contentWindow: {postMessage: (data, origin) => requests.push({id, data, origin})},
  matches: selector => selector === 'iframe[data-shootcal-embed]',
  style: {},
  getBoundingClientRect: () => ({top: -120}),
});
const blankFrame = frame(3);
blankFrame.contentDocument = {URL: 'about:blank'};
const frames = [frame(0), frame(1), blankFrame];
const handlers = {};
const scrolls = [];
vm.runInNewContext(fs.readFileSync(require.resolve('../assets/js/embed.js'), 'utf8'), {
  window: {addEventListener: (name, fn) => handlers[name] = fn, scrollBy: args => scrolls.push(args)},
  document: {
    querySelectorAll: () => frames,
    addEventListener: (name, fn, capture) => {
      assert.equal(name, 'load');
      assert.equal(capture, true);
      handlers[name] = fn;
    },
  },
});
assert.deepEqual(JSON.parse(JSON.stringify(requests)), [0, 1].map(id => ({
  id, data: {shootcalEmbed: 1, requestHeight: true}, origin: 'https://api.shootcal.com',
})));
const laterFrame = frame(2);
frames.push(laterFrame);
handlers.load({target: laterFrame});
handlers.load({target: {matches: () => false}});
assert.equal(requests.length, 3);
assert.deepEqual(JSON.parse(JSON.stringify(requests[2])), {
  id: 2, data: {shootcalEmbed: 1, requestHeight: true}, origin: 'https://api.shootcal.com',
});
handlers.load({target: blankFrame});
assert.equal(requests.length, 3);
blankFrame.contentDocument = null;
handlers.load({target: blankFrame});
assert.equal(requests.length, 4);
assert.equal(requests[3].id, 3);
assert.equal(requests[3].origin, 'https://api.shootcal.com');
const message = (source, data, origin = 'https://api.shootcal.com') => handlers.message({source, data, origin});
message(frames[1].contentWindow, {shootcalEmbed: 1, height: 810.2});
assert.equal(frames[1].style.height, '811px');
assert.equal(frames[0].style.height, undefined);
message(frames[0].contentWindow, {shootcalEmbed: 1, height: 450});
assert.equal(frames[0].style.height, '450px');
// Session grid -> selected session -> All sessions: the child must be able to
// grow back after the shorter booking view without resizing another instance.
for (const height of [812, 742, 812]) {
  message(frames[0].contentWindow, {shootcalEmbed: 1, height});
  assert.equal(frames[0].style.height, height + 'px');
  assert.equal(frames[1].style.height, '811px');
}
for (const height of [Infinity, NaN, -10, 0, 20001, '810']) message(frames[1].contentWindow, {shootcalEmbed: 1, height});
message({}, {shootcalEmbed: 1, height: 1000});
message(frames[1].contentWindow, {shootcalEmbed: 1, height: 1000}, 'https://evil.example');
assert.equal(frames[1].style.height, '811px');
message(frames[1].contentWindow, {shootcalEmbed: 1, height: 390, scrollToTop: true});
assert.equal(frames[1].style.height, '390px');
assert.deepEqual(JSON.parse(JSON.stringify(scrolls)), [{top: -136, behavior: 'auto'}]);
message(laterFrame.contentWindow, {shootcalEmbed: 1, height: 760});
assert.equal(laterFrame.style.height, '760px');
assert.equal(frames[0].style.height, '812px');
const beforeTheme = requests.length;
message(frames[0].contentWindow, {shootcalThemeReady: 1});
assert.equal(requests.length, beforeTheme + 1);
assert.deepEqual(JSON.parse(JSON.stringify(requests[beforeTheme])), {id: 0, data: {shootcalTheme: 1, theme: 'light'}, origin: 'https://api.shootcal.com'});
message(frames[0].contentWindow, {shootcalThemeReady: 1}, 'https://evil.example');
assert.equal(requests.length, beforeTheme + 1);
console.log('PASS: trusted handshake on init and lazy load, independent frames, shrinking, origin/source checks, bounded height, theme sync, and booking scroll');
