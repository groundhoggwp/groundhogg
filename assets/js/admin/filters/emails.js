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

  const OwnerPicker = (userIds, updateFilter) => ItemPicker({
    id: `select-users`,
    noneSelected: __('Select a user...', 'groundhogg'),
    selected: userIds.map(user_id => {

      if (user_id == 0) {
        return { id: 0, text: __('The contact owner', 'groundhogg') }
      }

      return { id: user_id, text: userText(user_id, 'user_email') }
    }),
    multiple: true,
    style: {
      flexGrow: 1,
    },
    isValidSelection: id => id === 0 || getOwner(id),
    fetchOptions: (search) => {
      search = new RegExp(search, 'i')

      let options = [
        ...Groundhogg.filters.owners.map(u => ( { id: u.ID, text: u.data.display_name } )),
        { id: 0, text: __('The contact owner', 'groundhogg') },
      ].filter(({ text }) => text.match(search))

      return Promise.resolve(options)
    },
    onChange: items => {
      updateFilter({
        users: items.map(({ id }) => id),
      })
    },
  })

  // the sender profiles, [ { value, text } ], from the emails list
  const senderOptions = () => window.GroundhoggTableFilters?.senderOptions ?? []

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
          selected    : profiles.map(profile => ( { id: profile, text: senderText(profile) } )),
          multiple    : true,
          style       : {
            flexGrow: 1,
          },
          isValidSelection: id => senderOptions().some(({ value }) => value === id),
          fetchOptions: async search => {
            search = search.toLowerCase()
            return senderOptions().
              filter(({ text }) => text.toLowerCase().includes(search)).
              map(({ value, text }) => ( { id: value, text } ))
          },
          onChange    : items => updateFilter({
            profiles: items.map(({ id }) => id),
          }),
        }),
      ]),
    }))

    Registry.registerFilter(createFilter('from_user', 'From User', group, {
      display: ({ users = [] }) => {

        if (!users.length) {
          return 'Any user'
        }

        return sprintf('From %s', orList(users.map(user_id => {

          if (user_id == 0) {
            return bold(__('The contact owner', 'groundhogg'))
          }

          return bold(userText(user_id, 'user_email'))
        })))
      },
      edit: ({ users = [], updateFilter }) => Fragment([
        OwnerPicker(users, updateFilter),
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
        OwnerPicker(users, updateFilter),
      ]),
    }))

    Registry.registerFilter(createFilter('funnel', 'Flow', group, {
      display: ({ funnel_id = false }) => {

        if (!funnel_id) {
          return 'Any flow'
        }

        return sprintf('In flow %s', bold( FunnelsStore.get(funnel_id).data.title ) )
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

    Registry.registerFilter(Groundhogg.filters.createPastDateFilter('sent', 'Sent', group, {
      display: () => 'Sent at least once',
    } ) )

    Registry.registerFilter(createFilter('unused', 'Unused', group, {
      display: () => 'Unused in any flows, broadcasts, and has not been sent in the last 6 months',
      edit: () => Fragment([
        'This filter has no settings.'
      ])
    } ) )
  }

  if ( window.GroundhoggTableFilters ){
    registerEmailFilters( GroundhoggTableFilters.FilterRegistry )
  }

  Groundhogg.filters.registerEmailFilters = registerEmailFilters
})()
