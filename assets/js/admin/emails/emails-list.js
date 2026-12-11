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

  /**
   * Bulk edit the emails checked in the table: their sender and type, and the campaigns they're in. What's left
   * empty isn't changed.
   */
  const { dialog } = Groundhogg.element

  // the emails checked when the bulk edit was opened
  let bulkIds = []

  // the senders, with a first option that leaves each email's as it is
  const senderOptions = () => [
    {
      value: '',
      text : __('No change', 'groundhogg'),
    },
    // like Jane <jane@example.com>, which would be read as a tag
    ...( window.GroundhoggEmailsList?.senders ?? [] ).map(({
      value,
      text,
    }) => ( {
      value,
      text: escHTML(text),
    } )),
  ]

  /**
   * Picks campaigns that exist, for taking emails out of them
   */
  const ExistingCampaignsPicker = (id, onChange) => MakeEl.ItemPicker({
    id,
    noneSelected: __('Pick a campaign...', 'groundhogg'),
    selected    : [],
    fetchOptions: async search => ( await Groundhogg.stores.campaigns.fetchItems({
      search,
      limit: 20,
    }) ).map(({
      ID,
      data,
    }) => ( {
      id  : ID,
      text: data.name,
    } )),
    onChange    : items => onChange(items.map(item => item.id)),
  })

  const emailBulkEdit = SidebarEditor({
    id         : 'email-bulk',
    label      : __('Bulk edit emails', 'groundhogg'),
    rows       : false,
    urlParam   : null,
    load       : () => ( {
      ID   : 0,
      count: bulkIds.length,
    } ),
    draft      : () => ( {
      from_profile    : '',
      message_type    : '',
      add_campaigns   : [],
      remove_campaigns: [],
    } ),
    title      : ({ item }) => Span({
      style: {
        fontSize  : '16px',
        fontWeight: 600,
      },
    }, escHTML(sprintf(
      // translators: %s: how many emails are being edited
      _n('Edit %s email', 'Edit %s emails', item.count, 'groundhogg'), item.count.toLocaleString()))),
    panels     : ({
      draft,
      changed,
    }) => [
      Panel({
        id   : 'email-bulk-edit-details',
        title: __('Details', 'groundhogg'),
      }, [
        Field(__('Send from', 'groundhogg'), Select({
          id       : 'email-bulk-edit-from',
          className: 'full-width',
          options  : senderOptions(),
          selected : draft.from_profile,
          onChange : e => {
            draft.from_profile = e.target.value
            changed()
          },
        })),
        Field(__('Type', 'groundhogg'), Select({
          id       : 'email-bulk-edit-message-type',
          className: 'full-width',
          options  : {
            ''           : __('No change', 'groundhogg'),
            marketing    : __('Marketing', 'groundhogg'),
            transactional: __('Transactional', 'groundhogg'),
          },
          selected : draft.message_type,
          onChange : e => {
            draft.message_type = e.target.value
            changed()
          },
        }), __('Marketing emails are only sent to contacts who can be marketed to. Transactional emails are sent anyway, so keep them for things like receipts.', 'groundhogg')),
      ]),
      Panel({
        id   : 'email-bulk-edit-campaigns',
        title: __('Campaigns', 'groundhogg'),
      }, [
        Field(__('Add to campaigns', 'groundhogg'), CampaignsPicker('email-bulk-edit-add-campaigns', [], ids => {
          draft.add_campaigns = ids
          changed()
        })),
        Field(__('Remove from campaigns', 'groundhogg'), ExistingCampaignsPicker('email-bulk-edit-remove-campaigns', ids => {
          draft.remove_campaigns = ids
          changed()
        })),
      ]),
    ],
    save       : async ({
      item,
      draft,
    }) => {

      const result = await request({
        action          : 'groundhogg_save_email_bulk_edit',
        emails          : bulkIds.join(','),
        view            : view(),
        from_profile    : draft.from_profile,
        message_type    : draft.message_type,
        add_campaigns   : draft.add_campaigns.join(','),
        remove_campaigns: draft.remove_campaigns.join(','),
      })

      // the rows show what changed, unchecked. The quick edit's editor is the one that knows the table's rows.
      Object.entries(result.rows).forEach(([id, html]) => Groundhogg.emailQuickEdit.replaceRow(id, html))
      document.querySelectorAll('#bulk-action-selector-top, #bulk-action-selector-bottom').forEach(select => select.value = '-1')
      document.querySelectorAll('#cb-select-all-1, #cb-select-all-2').forEach(checkbox => checkbox.checked = false)

      dialog({
        // translators: %s: how many emails were changed
        message: sprintf(_n('%s email updated.', '%s emails updated.', result.updated, 'groundhogg'), result.updated.toLocaleString()),
      })

      // they would save over the changes when the editor saves
      if (result.skipped.length) {
        dialog({
          type   : 'error',
          // translators: %s: the titles of the emails that weren't changed
          message: escHTML(sprintf(__('Not changed, because they\'re open in the email editor: %s', 'groundhogg'), result.skipped.join(', '))),
        })
      }

      emailBulkEdit.close()

      return item
    },
    messages   : {
      // the save says how many were changed
      saved  : '',
      discard: __('You have unsaved changes to these emails. Discard them?', 'groundhogg'),
    },
  })

  /**
   * Open the bulk edit instead of posting the table's form, when Edit is the bulk action
   */
  document.addEventListener('click', e => {

    const apply = e.target.closest('#doaction, #doaction2')

    if (!apply) {
      return
    }

    const select = document.getElementById(apply.id === 'doaction' ? 'bulk-action-selector-top' : 'bulk-action-selector-bottom')

    if (!select || select.value !== 'bulk_edit') {
      return
    }

    e.preventDefault()

    bulkIds = [...document.querySelectorAll('#the-list input[name="email[]"]:checked')].map(checkbox => parseInt(checkbox.value))

    if (!bulkIds.length) {
      dialog({
        type   : 'error',
        message: __('Check the emails to edit first.', 'groundhogg'),
      })
      return
    }

    // a quick edit and the bulk edit open in the same place, so one closes the other
    const quickEdit = Groundhogg.emailQuickEdit.current()

    if (quickEdit && quickEdit.dirty) {
      dialog({
        type   : 'error',
        message: __('Save or discard the changes in the quick edit first.', 'groundhogg'),
      })
      return
    }

    Groundhogg.emailQuickEdit.close()
    emailBulkEdit.open(0, true)
  })

  // opening a quick edit closes the bulk edit, unless it has changes
  document.addEventListener('click', e => {

    const bulkEdit = emailBulkEdit.current()

    if (e.target.closest('.quick-edit-email') && bulkEdit && !bulkEdit.dirty) {
      emailBulkEdit.close()
    }
  }, true)

  Groundhogg.emailBulkEdit = emailBulkEdit

} )()
