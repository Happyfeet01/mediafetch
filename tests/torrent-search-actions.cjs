const assert = require('node:assert/strict')
const fs = require('node:fs')
const vm = require('node:vm')
const source = fs.readFileSync('src/actions/buttonActions.js', 'utf8')
  .replace(/^import .*$/gm, '').replace('export default {', 'const actions = {')
let handler, payload, removed = false, errorHandler, responseHandler, copies = 0
const row = { dataset: { link: 'magnet:?xt=urn:btih:0123456789012345678901234567890123456789' }, remove() { removed = true } }
const button = { disabled: false, classList: { contains: () => false },
  getAttribute: key => key === 'path' ? '/nextcloud/index.php/apps/mediafetch/new' : 'download-action-button',
  closest: selector => selector === '.table-row[data-link]' || selector === '.table-row[data-link]:not([data-gid])' ? row : null }
const helper = { loop() {}, getCounters() {}, setContentTableType() {}, t: value => value,
  error() {}, message() {}, httpClient(url) {
    assert.equal(url, '/nextcloud/index.php/apps/mediafetch/new')
    return { setErrorHandler(fn) { errorHandler = fn; return this }, setHandler(fn) { responseHandler = fn; return this },
      setData(data) { payload = data; return this }, send() {} }
  } }
vm.runInNewContext(source, { helper, console, Http: {}, Clipboard: class { Copy() { copies++ } },
  eventHandler: { add(type, target, selector, fn) { if (!handler) handler = fn } } })
// Register the actual production handlers.
vm.runInNewContext(source + '\nactions.run();', { helper, console, Http: {}, Clipboard: class { Copy() { copies++ } },
  eventHandler: { add(type, target, selector, fn) { if (!handler) handler = fn } } })
const event = { target: { closest: () => button }, stopPropagation() {}, preventDefault() {} }
handler(event)
assert.deepEqual(JSON.parse(JSON.stringify(payload)), { url: row.dataset.link })
assert.equal(button.disabled, true)
responseHandler({ error: 'failure' })
assert.equal(button.disabled, false)
assert.equal(removed, false)
handler(event)
errorHandler({ status: 404 })
assert.equal(button.disabled, false)
assert.equal(removed, false)
button.classList.contains = () => true
handler(event)
assert.equal(copies, 1)
assert.equal(removed, false)
button.classList.contains = () => false
handler(event)
responseHandler({ result: 'gid' })
assert.equal(removed, true)
let recentHandler, recentPayload, recentRemoved = false, recentResponseHandler, recentRequestUrl
const recentRow = { dataset: { gid: 'recent-gid', link: 'http://127.0.0.1:8099/whole.mp4', path: '/QaRecent', profile: 'music' },
  remove() { recentRemoved = true } }
const deleteButton = { id: 'delete-action-button', disabled: false, classList: { contains: () => false },
  getAttribute: key => key === 'path' ? '/apps/mediafetch/ytdl/delete' : 'delete-action-button',
  closest: selector => selector === '.table-row' || selector === '.table-row[data-gid]' ? recentRow : null }
const recentHelper = { loop() {}, getCounters() {}, setContentTableType() {}, t: value => value,
  error() {}, message() {}, httpClient(url) {
    recentRequestUrl = url
    return { setErrorHandler(fn) { return this }, setHandler(fn) { recentResponseHandler = fn; return this },
      setData(data) { recentPayload = data; return this }, send() {} }
  } }
vm.runInNewContext(source, { helper: recentHelper, console, Http: {}, Clipboard: class { Copy() {} },
  eventHandler: { add(type, target, selector, fn) { if (!recentHandler) recentHandler = fn } } })
vm.runInNewContext(source + '\nactions.run();', { helper: recentHelper, console, Http: {}, Clipboard: class { Copy() {} },
  eventHandler: { add(type, target, selector, fn) { if (!recentHandler) recentHandler = fn } } })
const deleteEvent = { target: { closest: () => deleteButton }, stopPropagation() {}, preventDefault() {} }
recentHandler(deleteEvent)
const recentBody = JSON.parse(JSON.stringify(recentPayload))
assert.equal(recentBody.gid, 'recent-gid')
assert.equal('text-input-value' in recentBody, false)
assert.equal('url' in recentBody, false)
assert.equal(recentRequestUrl, '/apps/mediafetch/ytdl/delete')
recentResponseHandler({ message: 'Entry removed' })
assert.equal(recentRemoved, true)
console.log('Torrent search: nested click, magnet submission, clipboard, success, failure and recent-row actions passed')
