( () => {

  const { createFilter } = Groundhogg.filters

  const {
    funnels: FunnelsStore,
    campaigns: CampaignsStore,
  } = Groundhogg.stores
  const { sprintf, __, _x, _n } = wp.i18n

  const {
    Fragment,
    ItemPicker,
  } = MakeEl

  const {
    bold,
    orList,
    andList,
    specialChars,
  } = Groundhogg.element

  const {
    getOwner,
  } = Groundhogg.user

  // a user who isn't an owner anymore, or never was like some authors, is #ID
  const userText = (user_id, field) => getOwner(user_id)?.data[field] ?? `#${ user_id }`

  const AuthorPicker = (userIds, updateFilter) => ItemPicker({
    id: `select-users`,
    noneSelected: __('Select a user...', 'groundhogg'),
    selected: userIds.map(user_id => ( { id: user_id, text: userText(user_id, 'display_name') } )),
    multiple: true,
    style: {
      flexGrow: 1,
    },
    isValidSelection: id => getOwner(id),
    fetchOptions: (search) => {
      search = search.toLowerCase()

      return Promise.resolve(Groundhogg.filters.owners.
        map(u => ( { id: u.ID, text: u.data.display_name } )).
        filter(({ text }) => text.toLowerCase().includes(search)))
    },
    onChange: items => {
      updateFilter({
        users: items.map(({ id }) => id),
      })
    },
  })

  // the sender profiles, [ { value, text } ]
  const senderOptions = () => Object.entries(Groundhogg.filters.sender_profiles ?? {}).
    map(([value, { display }]) => ( { value, text: display } ))

  const senderText = profile => senderOptions().find(({ value }) => value === profile)?.text ?? profile

  const registerEmailFilters = (Registry, group = 'table') => {

    Registry.registerFilter(createFilter('from_profile', __('Sender', 'groundhogg'), group, {
      display: ({ profiles = [] }) => {

        if (!profiles.length) {
          return __('Any sender', 'groundhogg')
        }

        /* translators: %s: one or more senders, like Jane Doe <jane@example.com> */
        // the display is Name <email>, which is HTML here
        return sprintf(__('From %s', 'groundhogg'), orList(profiles.map(profile => bold(specialChars(senderText(profile))))))
      },
      edit   : ({ profiles = [], updateFilter }) => Fragment([
        ItemPicker({
          id          : `select-senders`,
          noneSelected: __('Select a sender...', 'groundhogg'),
          // the picker renders text as HTML, so escape the <email> part
          selected    : profiles.map(profile => ( { id: profile, text: specialChars(senderText(profile)) } )),
          multiple    : true,
          style       : {
            flexGrow: 1,
          },
          isValidSelection: id => senderOptions().some(({ value }) => value === id),
          fetchOptions: async search => {
            search = search.toLowerCase()
            return senderOptions().
              filter(({ text }) => text.toLowerCase().includes(search)).
              map(({ value, text }) => ( { id: value, text: specialChars(text) } ))
          },
          onChange    : items => updateFilter({
            profiles: items.map(({ id }) => id),
          }),
        }),
      ]),
    }))

    Registry.registerFilter(createFilter('author', 'Author', group, {
      display: ({ users = [] }) => {

        if (!users.length) {
          return 'Any author'
        }

        return sprintf('Author is %s', orList(users.map(user_id => bold(userText(user_id, 'display_name')))))
      },
      edit: ({ users = [], updateFilter }) => Fragment([
        AuthorPicker(users, updateFilter),
      ]),
    }))

    Registry.registerFilter(createFilter('funnel', __('Used in flow', 'groundhogg'), group, {
      display: ({ funnel_id = false }) => {

        if (!funnel_id) {
          return __('Used in any flow', 'groundhogg')
        }

        /* translators: %s: the flow's title */
        return sprintf(__('Used in flow %s', 'groundhogg'), bold(specialChars(FunnelsStore.get(funnel_id)?.data.title ?? `#${ funnel_id }`)))
      },
      edit: ({ funnel_id = false, updateFilter }) => Fragment([
        ItemPicker({
          id: `select-a-funnel`,
          noneSelected: __('Select a flow...', 'groundhogg'),
          selected: funnel_id ? { id: funnel_id, text: FunnelsStore.get(funnel_id).data.title } : [],
          multiple: false,
          style: {
            flexGrow: 1,
          },
          fetchOptions: (search) => {
            return FunnelsStore.fetchItems({
              search,
            }).then(funnels => funnels.map(({ ID, data }) => ( { id: ID, text: data.title } )))
          },
          onChange: item => {
            if (!item) {
              updateFilter({
                funnel_id: null,
              })
              return
            }

            updateFilter({
              funnel_id: item.id,
            })
          },
        }),
      ]),
      preload: ({ funnel_id }) => {
        if (funnel_id) {
          return FunnelsStore.maybeFetchItem(funnel_id)
        }
      },
    }))


    Registry.registerFilter(createFilter('campaigns', 'Campaigns', group, {
      display: ({ campaigns = [] }) => {

        if (!campaigns.length) {
          return 'Any campaign'
        }

        return sprintf('Campaigns are %s', andList(campaigns.map(id => bold(CampaignsStore.get(id).data.name))))
      },
      edit: ({ campaigns = [], updateFilter }) => Fragment([
        ItemPicker({
          id: `select-campaigns`,
          noneSelected: __('Select campaigns...', 'groundhogg'),
          selected: campaigns.map(id => ( { id, text: CampaignsStore.get(id).data.name } )),
          multiple: true,
          style: {
            flexGrow: 1,
          },
          fetchOptions: async (search) => {
            let items = await CampaignsStore.fetchItems({
              search,
            })

            return items.map(({ ID: id, data: { name } }) => ( { id, text: name } ))
          },
          onChange: items => {
            updateFilter({
              campaigns: items.map(({ id }) => id),
            })
          },
        }),
      ]),
      preload: ({ campaigns = [] }) => {
        if (campaigns && campaigns.length) {
          return CampaignsStore.maybeFetchItems(campaigns)
        }
      },
    }))

    // shows as the name and the date range, like "Was sent in the last 7 days"
    Registry.registerFilter(Groundhogg.filters.createPastDateFilter('sent', __('Was sent', 'groundhogg'), group, {} ) )

    Registry.registerFilter(createFilter('unused', __('Is unused', 'groundhogg'), group, {
      display: () => __('Is unused: not in a flow or broadcast, and not sent in the last 6 months', 'groundhogg'),
      edit: () => Fragment([
        __('Emails that aren\'t in a flow or broadcast, and haven\'t been sent in the last 6 months.', 'groundhogg'),
      ])
    } ) )
  }

  if ( window.GroundhoggTableFilters ){
    registerEmailFilters( GroundhoggTableFilters.FilterRegistry )
  }

  Groundhogg.filters.registerEmailFilters = registerEmailFilters
})()
