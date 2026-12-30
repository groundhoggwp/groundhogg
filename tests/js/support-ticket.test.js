/**
 * The button that sends the support ticket always comes back when the ticket wasn't sent, with a message
 *
 * It only knew two error codes, and nothing handled a request that failed or an answer that isn't JSON, so the button
 * stayed grey with the loading dots, and nothing said the ticket hadn't been sent.
 *
 * Run with: npm run test:js
 */
const { test } = require('node:test')
const assert = require('node:assert/strict')
const fs = require('node:fs')
const path = require('node:path')
const vm = require('node:vm')

const source = fs.readFileSync(path.join(__dirname, '../../assets/js/admin/features/troubleshooter.js'), 'utf8')

const tick = () => new Promise(resolve => setTimeout(resolve, 0))

// whatever the page has that the test doesn't care about is there and does nothing
const lenient = (target = function () {}) => new Proxy(target, {
  get  : (t, key) => key in t ? t[key] : ( typeof key === 'symbol' || key === 'then' ) ? undefined : lenient(),
  apply: () => lenient(),
})

class Element {
  constructor (attributes = {}, children = []) {
    this.attributes = attributes
    this.children = children
  }
}

const element = (attributes, children) => new Element(attributes, children)

const find = (node, id) => {
  if (Array.isArray(node)) {
    return node.reduce((found, child) => found || find(child, id), null)
  }

  if (!( node instanceof Element )) {
    return null
  }

  return node.attributes.id === id ? node : find(node.children, id)
}

// Opens the last step of the ticket, types a name, and sends it. The request is answered by the given function
const submit = async answer => {

  const log = { dialogs: [], requests: [], unhandled: [], dots: 0 }
  const listeners = {}
  let page

  const onUnhandled = reason => log.unhandled.push(reason)
  process.on('unhandledRejection', onUnhandled)

  const window = {
    location        : { hash: '#ticket-4' },
    addEventListener: (event, callback) => listeners[event] = callback,
    scrollTo        : () => {},
  }

  const MakeEl = new Proxy({ makeEl: (tag, attributes, children) => element(attributes, children) }, {
    get: (t, key) => t[key] ?? element,
  })

  vm.runInNewContext(source, {
    window,
    MakeEl,
    console,
    history : { pushState: () => {}, replaceState: () => {} },
    document: {
      getElementById: () => ( { replaceChildren: node => page = node } ),
      createTextNode: text => text,
    },
    wp      : { i18n: { sprintf: s => s, __: s => s } },
    GroundhoggTroubleshooter: lenient({ safe_mode_enabled: true, ticket_defaults: { host: 'A host' }, recent_failed_events: [], missing_db_tables: [] }),
    Groundhogg: lenient({
      currentUser: { data: { user_email: 'someone@example.test', display_name: 'Someone' } },
      buildWithAI: null,
      stores     : lenient({}),
      api        : {
        ajax: async request => {
          log.requests.push(request)
          return answer()
        },
      },
      element    : lenient({
        dialog     : options => log.dialogs.push(options),
        loadingDots: () => {
          log.dots++
          return { stop: () => log.dots-- }
        },
      }),
    }),
  })

  listeners.DOMContentLoaded()

  find(page, 'name').attributes.onInput({ target: { value: 'Typed Name' } })

  const button = { disabled: false }
  const click = () => find(page, 'submit-ticket').attributes.onClick({ currentTarget: button })

  try {
    click()
    assert.equal(button.disabled, true, 'it cannot be pressed twice')
    assert.equal(log.dots, 1)
    await tick()
    await tick()
  }
  finally {
    process.off('unhandledRejection', onUnhandled)
  }

  return { log, button, click, page: () => page, has: id => !!find(page, id) }
}

const failed = data => () => ( { success: false, data } )

const failures = {
  'the request fails'                 : () => { throw new TypeError('Failed to fetch') },
  'the answer is not JSON'            : () => { throw new SyntaxError('Unexpected token < in JSON') },
  'WordPress did not handle it'       : () => 0,
  'the answer is empty'               : () => null,
  'it is an error without a code'     : failed(undefined),
  'it is an error with an empty list' : failed([]),
  'the code is one it does not know'  : failed([{ code: 'http_request_failed', message: 'cURL error 28' }]),
  'the ticket could not be created'   : failed([{ code: 'UNABLE_TO_CREATE_TICKET', message: 'No' }]),
}

for (const [name, answer] of Object.entries(failures)) {
  test(`the button comes back with an error when ${ name }`, async () => {

    const { log, button, click, has } = await submit(answer)

    assert.equal(button.disabled, false, 'the button can be used again')
    assert.equal(log.dots, 0, 'the dots stopped')
    assert.equal(log.dialogs.length, 1)
    assert.equal(log.dialogs[0].type, 'error')
    assert.ok(log.dialogs[0].message)
    assert.deepEqual(log.unhandled, [])
    assert.ok(has('submit-ticket'), 'still on the same step')

    // and trying again sends what they typed
    click()
    await tick()
    assert.equal(log.requests.length, 2)
    assert.equal(log.requests[1].name, 'Typed Name')
    assert.equal(log.requests[1].host, 'A host')
  })
}

test('what the server says went wrong is shown as text', async () => {
  const { log } = await submit(failed([{ code: 'other', message: 'No <img src=x onerror=alert(1)>' }]))

  assert.match(log.dialogs[0].message, /No &lt;img/)
  assert.doesNotMatch(log.dialogs[0].message, /<img/)
})

test('an invalid license goes to the license step', async () => {
  const { log, has } = await submit(failed([{ code: 'license_check_failed', message: 'Expired' }]))

  assert.equal(log.dots, 0)
  assert.equal(log.dialogs[0].type, 'error')
  assert.ok(has('license'))
})

test('a ticket that was sent says so', async () => {
  const { log, has } = await submit(() => ( { success: true } ))

  assert.equal(log.dots, 0)
  assert.equal(log.dialogs.length, 1)
  assert.notEqual(log.dialogs[0].type, 'error')
  assert.equal(has('submit-ticket'), false)
})
