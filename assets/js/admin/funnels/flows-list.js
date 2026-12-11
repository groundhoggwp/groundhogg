/**
 * Quick edit a flow from the flows table: its title, status, description and campaigns. The flow editor is for its
 * steps.
 */
( () => {

  const {
    SidebarEditor,
  } = Groundhogg

  const {
    Panel,
    Field,
    CampaignsPicker,
  } = SidebarEditor

  const { ajax } = Groundhogg.api

  const {
    Textarea,
  } = MakeEl

  const { __ } = wp.i18n

  /**
   * Post to admin-ajax, throwing the error message when it fails
   */
  const request = async data => {

    let response = await ajax(data)

    if (!response.success) {
      throw new Error(( response.data && response.data.message ) || '')
    }

    return response.data
  }

  // the table's view, so a saved row gets that view's row actions
  const view = () => new URL(window.location.href).searchParams.get('view') ?? ''

  Groundhogg.flowQuickEdit = SidebarEditor({
    id         : 'flow',
    label      : __('Quick edit flow', 'groundhogg'),
    editLinks  : '.quick-edit-flow',
    urlParam   : 'quick_edit',
    load       : flow => request({
      action: 'groundhogg_flow_quick_edit',
      flow,
      view  : view(),
    }),
    draft      : item => ( {
      title      : item.title,
      status     : item.status,
      description: item.description,
      campaigns  : item.campaigns.map(campaign => campaign.id),
    } ),
    name       : {
      key        : 'title',
      placeholder: __('Flow title', 'groundhogg'),
    },
    // archived flows are restored from the table first
    status     : {
      key     : 'status',
      active  : 'active',
      inactive: 'inactive',
      messages: {
        activated  : __('Flow activated!', 'groundhogg'),
        deactivated: __('Flow deactivated!', 'groundhogg'),
      },
    },
    panels     : ({
      item,
      draft,
      changed,
    }) => [
      Panel({
        id   : 'flow-quick-edit-details',
        title: __('Details', 'groundhogg'),
      }, [
        Field(__('Description', 'groundhogg'), Textarea({
          id       : 'flow-editor-description',
          className: 'full-width',
          rows     : 4,
          value    : draft.description,
          onInput  : e => {
            draft.description = e.target.value
            changed()
          },
        }), __('What the flow is for. It\'s also in the flow editor\'s settings.', 'groundhogg')),
        Field(__('Campaigns', 'groundhogg'), CampaignsPicker('flow-editor-campaigns', item.campaigns, ids => {
          draft.campaigns = ids
          changed()
        }), __('Use campaigns to organize your flows, with terms like Black Friday or Sales.', 'groundhogg')),
      ]),
    ],
    save       : ({
      item,
      draft,
    }) => request({
      action     : 'groundhogg_save_flow_quick_edit',
      flow       : item.ID,
      view       : view(),
      title      : draft.title,
      status     : draft.status,
      description: draft.description,
      campaigns  : draft.campaigns.join(','),
    }),
    moreActions: item => [
      {
        key     : 'edit',
        text    : __('Open the flow editor', 'groundhogg'),
        onSelect: item => window.location.href = item.edit_url,
      },
      {
        key     : 'report',
        text    : __('Report', 'groundhogg'),
        onSelect: item => window.location.href = item.report_url,
      },
      {
        key     : 'export',
        text    : __('Export', 'groundhogg'),
        onSelect: item => window.location.href = item.export_url,
      },
    ],
    messages   : {
      saved     : __('Flow saved!', 'groundhogg'),
      saveFailed: __('The flow could not be saved.', 'groundhogg'),
      discard   : __('You have unsaved changes to this flow. Discard them?', 'groundhogg'),
    },
  })

} )()
