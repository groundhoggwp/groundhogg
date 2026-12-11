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

  /**
   * Quick edit an email from the emails table: its title, status, subject line, preview text, sender, type and
   * campaigns. The email editor is for its content.
   */
  const {
    SidebarEditor,
  } = Groundhogg

  const {
    Panel,
    Field,
    CampaignsPicker,
  } = SidebarEditor

  const {
    Input,
    Select,
  } = MakeEl

  /**
   * Post to admin-ajax, throwing the error message when it fails
   */
  const request = async data => {

    let response = await Groundhogg.api.ajax(data)

    if (!response.success) {
      throw new Error(( response.data && response.data.message ) || '')
    }

    return response.data
  }

  // the table's view, so a saved row gets that view's row actions
  const view = () => new URL(window.location.href).searchParams.get('view') ?? ''

  Groundhogg.emailQuickEdit = SidebarEditor({
    id         : 'email',
    label      : __('Quick edit email', 'groundhogg'),
    editLinks  : '.quick-edit-email',
    urlParam   : 'quick_edit',
    load       : email => request({
      action: 'groundhogg_email_quick_edit',
      email,
      view  : view(),
    }),
    draft      : item => ( {
      title       : item.title,
      status      : item.status,
      subject     : item.subject,
      pre_header  : item.pre_header,
      from_profile: item.from_profile,
      message_type: item.message_type,
      campaigns   : item.campaigns.map(campaign => campaign.id),
    } ),
    name       : {
      key        : 'title',
      placeholder: __('Email title', 'groundhogg'),
    },
    // like the email editor's header: Publish a draft, Move to draft a ready one
    status     : {
      key              : 'status',
      active           : 'ready',
      inactive         : 'draft',
      labels           : {
        activate  : __('Publish', 'groundhogg'),
        deactivate: __('Move to draft', 'groundhogg'),
      },
      confirmDeactivate: {
        alert      : `<p>${ __('Move this email to draft? Flows and broadcasts won\'t send it until it\'s published again.', 'groundhogg') }</p>`,
        confirmText: __('Move to draft', 'groundhogg'),
      },
      messages         : {
        activated  : __('Email published!', 'groundhogg'),
        deactivated: __('Email moved to draft.', 'groundhogg'),
      },
    },
    panels     : ({
      item,
      draft,
      changed,
    }) => item.is_block ? [] : [
      Panel({
        id   : 'email-quick-edit-details',
        title: __('Details', 'groundhogg'),
      }, [
        Field(__('Subject line', 'groundhogg'), Input({
          id       : 'email-editor-subject',
          className: 'full-width',
          value    : draft.subject,
          onInput  : e => {
            draft.subject = e.target.value
            changed()
          },
        })),
        Field(__('Preview text', 'groundhogg'), Input({
          id       : 'email-editor-pre-header',
          className: 'full-width',
          value    : draft.pre_header,
          onInput  : e => {
            draft.pre_header = e.target.value
            changed()
          },
        }), __('Shown after the subject line in most inboxes.', 'groundhogg')),
        Field(__('Send from', 'groundhogg'), Select({
          id       : 'email-editor-from',
          className: 'full-width',
          // like Jane <jane@example.com>, which would be read as a tag
          options  : item.senders.map(({
            value,
            text,
          }) => ( {
            value,
            text: escHTML(text),
          } )),
          selected : draft.from_profile,
          onChange : e => {
            draft.from_profile = e.target.value
            changed()
          },
        })),
        Field(__('Type', 'groundhogg'), Select({
          id       : 'email-editor-message-type',
          className: 'full-width',
          options  : {
            marketing    : __('Marketing', 'groundhogg'),
            transactional: __('Transactional', 'groundhogg'),
          },
          selected : draft.message_type,
          onChange : e => {
            draft.message_type = e.target.value
            changed()
          },
        }), __('Marketing emails are only sent to contacts who can be marketed to. Transactional emails are sent anyway, so keep them for things like receipts.', 'groundhogg')),
        Field(__('Campaigns', 'groundhogg'), CampaignsPicker('email-editor-campaigns', item.campaigns, ids => {
          draft.campaigns = ids
          changed()
        })),
      ]),
    ],
    save       : ({
      item,
      draft,
    }) => request({
      action      : 'groundhogg_save_email_quick_edit',
      email       : item.ID,
      view        : view(),
      title       : draft.title,
      status      : draft.status,
      subject     : draft.subject,
      pre_header  : draft.pre_header,
      from_profile: draft.from_profile,
      message_type: draft.message_type,
      campaigns   : draft.campaigns.join(','),
    }),
    moreActions: item => [
      {
        key     : 'edit',
        text    : __('Open the email editor', 'groundhogg'),
        onSelect: item => window.location.href = item.edit_url,
      },
    ],
    messages   : {
      saved     : __('Email saved!', 'groundhogg'),
      saveFailed: __('The email could not be saved.', 'groundhogg'),
      discard   : __('You have unsaved changes to this email. Discard them?', 'groundhogg'),
    },
  })

} )()
