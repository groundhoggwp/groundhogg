( () => {

  const {
    escHTML,
    adminPageURL,
  } = Groundhogg.element

  const {
    __,
    _n,
    sprintf,
  } = wp.i18n

  const {
    Sidebar,
    Div,
    Span,
    H4,
    Pg,
    An,
    Ul,
    Li,
  } = MakeEl

  /**
   * A flow that sends the email, with a link to each of its steps that does
   *
   * @param {{title: string, url: string, active: boolean, steps: {title: string, url: string}[]}} flow
   * @return {HTMLElement}
   */
  const Flow = flow => Div({ className: 'gh-used-in-flow' }, [
    Div({ className: 'display-flex gap-5 align-center' }, [
      An({ href: flow.url }, escHTML(flow.title)),
      flow.active ? null : Span({ className: 'pill colorless' }, __('Inactive', 'groundhogg')),
    ]),
    Ul({}, flow.steps.map(step => Li({}, An({ href: step.url }, escHTML(step.title))))),
  ])

  /**
   * Where an email is sent from, in a panel that slides in
   *
   * @param {string} title the email's
   * @param {{flows: Object[], broadcasts: {when: string, status: string, url: string}[], broadcast_count: number}} usage
   * @return {HTMLElement}
   */
  const UsedInSidebar = (title, usage) => Sidebar({
    className: 'gh-used-in-sidebar',
    header   : escHTML(title),
  }, [
    usage.flows.length ? Div({ className: 'gh-used-in-section' }, [
      H4({}, __('Flows', 'groundhogg')),
      ...usage.flows.map(Flow),
    ]) : null,
    usage.broadcast_count ? Div({ className: 'gh-used-in-section' }, [
      H4({}, __('Broadcasts', 'groundhogg')),
      Ul({}, usage.broadcasts.map(broadcast => Li({}, [
        An({ href: broadcast.url }, escHTML(broadcast.when)),
        ' ',
        Span({ className: 'gh-text small' }, escHTML(broadcast.status)),
      ]))),
      // only the newest are listed
      usage.broadcast_count > usage.broadcasts.length ? Pg({ className: 'gh-text small' }, [
        // translators: %s: how many broadcasts aren't listed
        escHTML(sprintf(_n('And %s older one.', 'And %s older ones.', usage.broadcast_count - usage.broadcasts.length, 'groundhogg'),
          ( usage.broadcast_count - usage.broadcasts.length ).toLocaleString())),
        ' ',
        An({ href: adminPageURL('gh_broadcasts', { layout: 'table' }) }, __('All broadcasts', 'groundhogg')),
      ]) : null,
    ]) : null,
  ])

  let open = null

  document.addEventListener('click', e => {

    const button = e.target.closest('.gh-email-used-in')

    if (!button) {
      return
    }

    // one at a time
    open?.remove()

    open = UsedInSidebar(button.dataset.title, JSON.parse(button.dataset.usage))
  })

} )()
