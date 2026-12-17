( ($) => {

  const {
    Div,
    H2,
    H3,
    Input,
    Toggle,
    Label,
    H1,
    Fragment,
    Span,
    An,
    Nav,
    Img,
    Pg,
    Bold,
    Button,
    Dashicon,
    Skeleton,
    Modal,
    makeEl,
  } = MakeEl

  const {
    sprintf,
    __,
    _x,
    _n,
  } = wp.i18n

  const {
    ContactListItem,
    ContactList,
    FeedbackModal,
  } = Groundhogg.components

  const {
    ReportTable,
  } = Groundhogg.reporting

  const {
    icons,
    adminPageURL,
    moreMenu,
    escHTML,
  } = Groundhogg.element

  const {
    userHasCap,
  } = Groundhogg.user

  const {
    ajax,
    get,
  } = Groundhogg.api

  const { formatNumber, formatDateTime } = Groundhogg.formatting

  const isWidgetDisabled = id => {
    let disabledWidgets = JSON.parse(localStorage.getItem('gh_disabled_widgets')) || []
    return disabledWidgets.includes(id)
  }
  const isWidgetCollapsed = id => {
    let collapsedWidgets = JSON.parse(localStorage.getItem('gh_collapsed_widgets')) || []
    return collapsedWidgets.includes(id)
  }

  const toggleWidget = (id) => {
    let disabledWidgets = JSON.parse(localStorage.getItem('gh_disabled_widgets')) || []
    if (disabledWidgets.includes(id)) {
      disabledWidgets.splice(disabledWidgets.indexOf(id), 1)
    }
    else {
      disabledWidgets.push(id)
    }
    localStorage.setItem('gh_disabled_widgets', JSON.stringify(disabledWidgets))
    morphDashboard()
  }

  const collapseWidget = (id) => {
    let disabledWidgets = JSON.parse(localStorage.getItem('gh_collapsed_widgets')) || []
    if (disabledWidgets.includes(id)) {
      disabledWidgets.splice(disabledWidgets.indexOf(id), 1)
    }
    else {
      disabledWidgets.push(id)
    }
    localStorage.setItem('gh_collapsed_widgets', JSON.stringify(disabledWidgets))
  }

  const DASHBOARD_LAYOUT_KEY = 'gh_dashboard_widget_order'

  // The order widgets would appear in if the user has never customized anything
  const getDefaultLayout = () => {
    const layout = { 1: [], 2: [], 3: [] }
    Widgets.keys().forEach(id => {
      const col = Widgets.get(id).col || 1
      if (!layout[col]) {
        layout[col] = []
      }
      layout[col].push(id)
    })
    return layout
  }

  // The default layout, overridden by whatever order/columns the user has dragged widgets into
  const getDashboardLayout = () => {

    const layout = getDefaultLayout()

    let saved
    try {
      saved = JSON.parse(localStorage.getItem(DASHBOARD_LAYOUT_KEY))
    }
    catch (e) {
      saved = null
    }

    if (!saved) {
      return layout
    }

    const placed = []

    Object.keys(layout).forEach(col => {
      layout[col] = (saved[col] || []).filter(id => {
        if (!Widgets.has(id) || placed.includes(id)) {
          return false
        }
        placed.push(id)
        return true
      })
    })

    // Append any widgets missing from the saved layout, e.g. newly added widgets
    Widgets.keys().forEach(id => {
      if (placed.includes(id)) {
        return
      }
      const col = Widgets.get(id).col || 1
      layout[col].push(id)
    })

    return layout
  }

  const saveDashboardLayout = layout => localStorage.setItem(DASHBOARD_LAYOUT_KEY, JSON.stringify(layout))

  // Reads the current on-screen widget order for each column and persists it
  const syncDashboardLayoutFromDOM = () => {

    const layout = getDashboardLayout()

    Object.keys(layout).forEach(col => {
      const colEl = document.getElementById(`dashboard-col-${ col }`)

      if (!colEl) {
        return
      }

      const visibleIds = [ ...colEl.children ].map(el => el.dataset.id)
      const hiddenIds = layout[col].filter(id => isWidgetDisabled(id))

      layout[col] = [ ...visibleIds, ...hiddenIds ]
    })

    saveDashboardLayout(layout)
  }

  const Widget = ({
    id,
    name = '',
    feedback = false,
    render = () => {},
  }) => {

    if (isWidgetDisabled(id)) {
      return null
    }

    const morph = () => morphdom(document.getElementById(`${ id }-widget`), El())

    const El = () => Div({
      id       : `${ id }-widget`,
      dataId   : id,
      className: `gh-panel ${ isWidgetCollapsed(id) ? 'closed' : '' }`,
    }, [
      Div({ className: `gh-panel-header` }, [
        H2({}, name),
        feedback && !Groundhogg.isWhiteLabeled ? An({
          href       : '#',
          className  : 'feedback-modal',
          dataSubject: `${ name } dashboard widget`,
          style      : {
            padding: '8px',
          },
        }, __('Feedback', 'groundhogg')) : null,
        Button({
          className: 'toggle-indicator',
          onClick  : e => {
            collapseWidget(id)
            morph()
          },
        }),
      ]),
      isWidgetCollapsed(id) ? null : render(),
    ])

    return El()
  }

  const WidgetColumn = (col = 0) => Div({
    id       : `dashboard-col-${ col }`,
    className: 'display-flex column gap-20 full-width span-4 dashboard-widget-column',
    onCreate : el => {
      $(el).sortable({
        items               : '> .gh-panel',
        handle              : '.gh-panel-header > h2',
        connectWith         : '.dashboard-widget-column',
        placeholder         : 'sortable-placeholder',
        forcePlaceholderSize: true,
        start               : (e, ui) => {
          ui.placeholder.height(ui.item.height())
        },
        update              : (e, ui) => {
          syncDashboardLayoutFromDOM()
        },
      })
    },
  }, getDashboardLayout()[col].map(id => {

    const item = Widgets.get(id)

    if (!item) {
      return null
    }

    try {
      return Widget({
        id,
        ...item,
      })
    }
    catch (e) {
      // error notice for the widget
      return Widget({
        id,
        ...item,
        render: () => Div({
          className: 'inside'
        }, Pg({
          className: 'gh-text danger red error'
        }, __('Something went wrong with this widget.', 'groundhogg')))
      })
    }
  }))

  const WidgetsColumns = () => Div({
    className: 'display-grid gap-20',
    style    : {
      padding: '20px',
    },
  }, [

    WidgetColumn(1),
    WidgetColumn(2),
    WidgetColumn(3),

  ])

  const Header = () => Div({
    id       : 'dashboard-header',
    className: 'gh-header sticky no-padding display-flex flex-start',
  }, [
    Groundhogg.isWhiteLabeled ? Span({ className: 'white-label-icon'}, Groundhogg.whiteLabelName ) : icons.groundhogg,
    H1({}, sprintf(__(`👋 Hey %s!`, 'groundhogg'), Groundhogg.currentUser.data.display_name)),
    Groundhogg.notices.isDismissed( 'review-please' ) || ! userHasCap( 'install_plugins' ) ? null : An({
      href: '#gh-review-please',
      className: 'gh-button secondary effect-balanced-reflection small',
    }, '⭐⭐⭐⭐⭐🙏'),
    An({
      href: '#gh-show-notifications',
      className: `gh-button secondary text icon ${ GroundhoggNotifications.unread > 0 ? 'gh-has-notifications unread-notices' : ''}`
    }, Dashicon('bell')),
    Button({
      className: 'gh-button primary more-nav small',
      id       : 'quick-actions',
      onClick  : e => {
        moreMenu(e.currentTarget, [
          {
            key     : 'broadcast',
            text: __('Schedule a broadcast', 'groundhogg'),
            onSelect: () => {
              window.open(adminPageURL('gh_broadcasts', { action: 'add' }), '_self')
            },
          },
          {
            key     : 'funnel',
            text: __('Create a flow', 'groundhogg'),
            onSelect: () => {
              window.open(adminPageURL('gh_funnels', { action: 'add' }), '_self')
            },
          },
          {
            key     : 'reports',
            text: __('View reports', 'groundhogg'),
            onSelect: () => {
              window.open(adminPageURL('gh_reporting'), '_self')
            },
          },
        ])

      },
    }, __('Quick Actions', 'groundhogg')),
    Button({
      className: 'gh-button secondary icon text',
      id       : 'dashboard-more',
      style    : {
        marginRight: '10px',
      },
      onClick  : e => {
        moreMenu(e.currentTarget, [
          {
            key     : 'preferences',
            text: _x('Preferences', 'as in dashboard widget preferences', 'groundhogg'),
            onSelect: () => {
              Modal({}, morph => Div({}, [
                H2({}, 'Widgets'),
                ...Widgets.map((item, id) => Div({
                  className: 'display-flex gap-10',
                  style    : {
                    marginBottom: '10px',
                  },
                }, [
                  Toggle({
                    checked : !isWidgetDisabled(id),
                    id      : `toggle-${ id }`,
                    onChange: e => {
                      toggleWidget(id)
                    },
                  }),
                  Label({
                    for: `toggle-${ id }`,
                  }, item.name),
                ])),
              ]))
            },
          },
          Groundhogg.isWhiteLabeled ? null : {
            key     : 'feedback',
            text    : 'Feedback',
            onSelect: e => {
              FeedbackModal({
                subject: 'My Dashboard',
              })
            },
          },
        ])
      },
    }, icons.verticalDots),
  ])

  const Dashboard = () => Div({
    id: 'dashboard',
  }, [
    WidgetsColumns(),
  ])

  const morphDashboard = () => morphdom(document.getElementById('dashboard'), Dashboard())

  const Checklist = ({
    id,
    items,
    buttonText = __('Finish Task', 'groundhogg'),
    moreText = __('Instructions', 'groundhogg'),
    handleDismiss = id => {}
  }) => {

    const State = Groundhogg.createState({})
    const isExpanded = index => State.get(`expand${ index + 1 }`)

    return Div({
      id,
      className: 'onboarding-checklist',
    }, morph => Fragment(items.map(({
      title,
      description = '',
      completed = false,
      fix = '#',
      more = false,
      id = ''
    }, i) => Div({
      className: `checklist-item checklist-row ${ completed ? 'complete' : '' }`,
      id       : `checklist-item-${ i + 1 }`,
      style    : {
        paddingLeft: '10px',
      },
    }, [
      Div({
        id       : `checklist-item-toggle-${ i + 1 }`,
        className: 'display-flex gap-10 align-center',
        onClick  : e => {

          if (completed) {
            return
          }

          State.set({
            [`expand${ i + 1 }`]: !isExpanded(i),
          })
          morph()
        },
      }, [
        completed ? '✅' : '❌',
        Pg({
          style: {
            fontWeight: isExpanded(i) ? '500' : '400',
            margin    : '0',
            fontSize  : '14px',
            flexGrow  : 1,
          },
        }, title),
        !completed ? isExpanded(i) ? Dashicon('arrow-up-alt2') : Dashicon('arrow-down-alt2') : null,
      ]),
      State.get(`expand${ i + 1 }`) ? Fragment([
        Pg({}, description),
        An({
          href     : fix,
          className: 'gh-button primary small',
          target   : '_blank',
        }, buttonText),
        ' ',
        more && !Groundhogg.isWhiteLabeled ? Fragment([ An({
          href     : more,
          className: 'gh-button primary text small',
          target   : '_blank',
          id       : `more-info-${ i + 1 }`,
        }, moreText), ' ' ]): null,
        Button({
          className: 'gh-button secondary small text',
          onClick  : e => handleDismiss( id )
        }, __('Mark complete', 'groundhogg')),
      ]) : null,
    ]))))
  }

  const News = () => {

    const State = Groundhogg.useState({
      loaded: false,
      items : [],
    }, News)

    return Div({
      id            : 'my-news',
      dataUtmContent: 'news',
      style         : {
        maxHeight: '500px',
        overflow : 'auto',
      },
    }, morph => {

      if (!State.loaded) {

        ajax({
          action: 'gh_get_news',
        }).then(r => {

          State.set({
            loaded: true,
            items : r,
          })

          morph()

        })

        return Skeleton({
          style: {
            padding: '20px',
          },
        }, [
          'full',
          'full',
          'full',
        ])
      }

      // plain text from groundhogg.io, see Welcome_Page::ajax_get_news(), escaped because MakeEl reads strings as HTML
      return Fragment(
        ( Array.isArray(State.items) ? State.items : [] ).slice(0, 5).map(item => makeEl('article', {
          style: {
            padding: '10px',
          },
        }, [
          item.image ? An({
            href  : item.link,
            target: '_blank',
          }, Img({ src: item.image })) : null,
          H3({
            style: {
              marginTop: 10,
            },
          }, An({
            href  : item.link,
            target: '_blank',
          }, escHTML(item.title))),
          Pg({}, escHTML(item.excerpt)),
        ])),
      )
    })

  }
  const QuickStart = () => {

    const State = Groundhogg.useState({
      loaded: false,
      items : [],
    }, QuickStart)

    return Div({
      id: 'my-checklist',
    }, morph => {

      if (!State.loaded) {

        ajax({
          action: 'gh_get_checklist_items',
        }).then(r => {

          State.set({
            loaded: true,
            items : r.data.items,
          })

          morph()

        })

        return Skeleton({
          style: {
            padding: '20px',
          },
        }, [
          'span-3',
          'span-9',
          'span-3',
          'span-9',
          'span-3',
          'span-9',
          'span-3',
          'span-9',
        ])
      }

      if (State.items.every(item => item.completed)) {
        return Pg({
          style: {
            textAlign: 'center',
          },
        }, __('You\'re all set!', 'groundhogg'))
      }

      return Fragment([
        Pg({
          style: {
            padding: '0 20px',
          },
        }, __('Click on a task to view additional details.', 'groundhogg')),
        Checklist({
          id   : 'quickstart-items',
          items: State.items,
          handleDismiss: id => {
            ajax({
              action: 'gh_dismiss_notice',
              notice: id,
            })
            State.items.find( item => item.id === id ).completed = true
            morph()
          }
        }),
      ])
    })
  }

  const Recommendations = () => {

    const State = Groundhogg.useState({
      loaded: false,
      items : [],
    }, Recommendations)

    return Div({
      id: 'my-recommendations',
    }, morph => {

      if (!State.loaded) {

        ajax({
          action: 'gh_get_recommendation_items',
        }).then(r => {

          State.set({
            loaded: true,
            items : r.data.items,
          })

          morph()

        })

        return Skeleton({
          style: {
            padding: '20px',
          },
        }, [
          'span-3',
          'span-9',
          'span-3',
          'span-9',
          'span-3',
          'span-9',
          'span-3',
          'span-9',
        ])
      }

      if (State.items.every(item => item.completed)) {
        return Pg({
          style: {
            textAlign: 'center',
          },
        }, __('No recommendations!', 'groundhogg'))
      }

      return Fragment([
        Pg({
          style: {
            padding: '0 20px',
          },
        }, __('Click on a recommendation to view additional details.', 'groundhogg')),
        Checklist({
          id        : 'recommendation-items',
          items     : State.items,
          buttonText: _x('Implement', 'verb: as in to accept and perform a recommendation', 'groundhogg'),
          handleDismiss: id => {
            ajax({
              action: 'gh_dismiss_notice',
              notice: id,
            })
            State.items.find( item => item.id === id ).completed = true
            morph()
          }
        }),
      ])
    })

  }
  const Summary = () => {

    const State = Groundhogg.useState({
      loaded: false,
    }, Summary)

    return Div({
      id: 'contact-reports',
    }, morph => {

      if (!State.loaded) {

        Promise.all([

          // daily report
          get(Groundhogg.api.routes.v4.reports, {
            reports: [
              'total_new_contacts',
              'total_confirmed_contacts',
              'total_engaged_contacts',
              'total_unsubscribed_contacts',
            ],
            range  : 'today',
          }).then(r => {
            State.set({
              today: r.reports,
            })
          }),

          // monthly report
          get(Groundhogg.api.routes.v4.reports, {
            reports: [
              'total_new_contacts',
              'total_confirmed_contacts',
              'total_engaged_contacts',
              'total_unsubscribed_contacts',
            ],
            range  : 'this_month',
          }).then(r => {
            State.set({
              month: r.reports,
            })
          }),

          // recently created contacts
          Groundhogg.stores.contacts.fetchItems({
            orderby: 'date_created',
            order  : 'DESC',
            limit  : 5,
          }).then(contacts => {
            State.set({
              contacts,
            })
          }),

        ]).then(() => {
          State.set({
            loaded: true,
          })

          morph()
        })

        return Skeleton({
          style: {
            padding: '20px',
          },
        }, [
          'half',
          'half',
          'full',
          'full',
        ])
      }

      const ReportHead = title => Bold({
        style: {
          borderBottom : '1px solid',
          marginBottom : '5px',
          paddingBottom: '5px',
        },
      }, title)
      const Stat = (title, report) => {

        let change = Span({
          className: 'percentage-change',
          style    : {
            fontWeight: 500,
            fontSize  : '12px',
            padding   : '2px',
            color     : report.compare.arrow.color === 'green' ? '#99cc00' : '#ff0000',
          },
        }, [
          report.compare.arrow.direction === 'up' ? '&#x25B4;' : '&#x25BE;',
          report.compare.percent,
        ])

        if (report.data.current == report.data.compare) {
          change = ''
        }

        return Div({
          className: 'display-flex space-between align-bottom',
        }, [
          Span({
            style: {
              fontSize: '12px',
              // fontWeight: 300
            },
          }, title),
          Span({}, [
            report.number,
            change,
          ]),
        ])
      }

      return Div({
        className: 'display-grid',
      }, [
        Div({
          className: 'half inside display-flex column',
        }, [
          ReportHead(_x('This month', 'as in a date-range', 'groundhogg')),
          Stat( __( 'New contacts', 'groundhogg' ), State.month.total_new_contacts),
          Stat( __( 'Confirmed', 'groundhogg' ), State.month.total_confirmed_contacts),
          Stat( __( 'Engaged', 'groundhogg' ), State.month.total_engaged_contacts),
          Stat( __( 'Unsubscribed', 'groundhogg' ), State.month.total_unsubscribed_contacts),
        ]),
        Div({
          className: 'half inside display-flex column',
        }, [
          ReportHead(_x('Today', 'as in a date-range', 'groundhogg')),
          Stat( __( 'New contacts', 'groundhogg' ), State.today.total_new_contacts),
          Stat( __( 'Confirmed', 'groundhogg' ), State.today.total_confirmed_contacts),
          Stat( __( 'Engaged', 'groundhogg' ), State.today.total_engaged_contacts),
          Stat( __( 'Unsubscribed', 'groundhogg' ), State.today.total_unsubscribed_contacts),
        ]),
        Div({
          className: 'full',
        }, [
          Div({
            style: {
              padding: '0 0 10px 20px',
            },
          }, Bold({}, __('Recent subscribers', 'groundhogg'))),
          ContactList(State.contacts, {
            itemProps: item => ( {
              className: 'contact-list-item clickable',
              onClick  : e => {
                window.open(item.admin, '_self')
              },
            } ),
          }),
        ]),
      ])
    })

  }

  const Subscribers = () => {

    const State = Groundhogg.useState({
      loaded: false,
    }, Subscribers)

    return Div({
      id: 'recent-subscribers',
    }, morph => {

      if (!State.loaded) {

        Promise.all([

          // recently created contacts
          Groundhogg.stores.contacts.fetchItems({
            orderby: 'date_created',
            order  : 'DESC',
            limit  : 5,
          }).then(contacts => {
            State.set({
              contacts,
            })
          }),

        ]).then(() => {
          State.set({
            loaded: true,
          })

          morph()
        })

        return Skeleton({
          style: {
            padding: '20px',
          },
        }, [
          'full',
          'full',
          'full',
        ])
      }
      return ContactList(State.contacts, {
        itemProps: item => ( {
          className: 'contact-list-item clickable',
          onClick  : e => {
            window.open(item.admin, '_self')
          },
        } ),
      })
    })
  }

  const Broadcasts = () => {

    const State = Groundhogg.useState({
      loaded: false,
    }, Broadcasts)

    return Div({
      id: 'broadcasts-report',
    }, morph => {

      if (!State.loaded) {

        get(Groundhogg.api.routes.v4.reports, {
          reports: [
            'table_all_broadcasts_performance',
          ],
          range  : 'this_week',
        }).then(r => {
          State.set({
            reports: r.reports,
            loaded : true,
          })
          morph()
        })

        return Skeleton({}, [
          'two-thirds',
          'third',
          'two-thirds',
          'third',
          'two-thirds',
          'third',
        ])
      }

      if (!State.reports.table_all_broadcasts_performance.data.length) {

        return Div({
          className: 'inside',
        }, [
          Pg({}, __('You haven\'t sent any broadcasts this week! 😱', 'groundhogg')),
          Pg({}, __('Send one to your subscribers before they forget about you.', 'groundhogg')),
          An({
            className: 'gh-button primary small',
            href     : adminPageURL('gh_broadcasts', {
              action: 'add',
            }),
          }, __('Send a broadcast!', 'groundhogg')),
        ])

      }

      return ReportTable('broadcasts', State.reports.table_all_broadcasts_performance)
    })
  }
  const Searches = () => {

    const State = Groundhogg.useState({
      loaded: false,
    }, Searches)

    return Div({
      id   : 'searches-table',
      style: {
        maxHeight: '500px',
        overflow : 'auto',
      },
    }, morph => {

      if (!State.loaded) {

        Groundhogg.stores.searches.fetchItems({
          counts: true,
        }).then(items => {
          State.set({
            loaded: true,
          })
          morph()
        })

        return Skeleton({}, [
          'span-9',
          'span-3',
          'span-9',
          'span-3',
          'span-9',
          'span-3',
        ])
      }

      if (!Groundhogg.stores.searches.hasItems()) {
        return Pg({
          style: {
            textAlign: 'center',
          },
        }, __('You don\'t have any saved searches.', 'groundhogg'))
      }

      return Div({
        className: 'gh-striped',
      }, Groundhogg.stores.searches.getItems().map(search => Div({
        className: 'row space-between',
        style    : {
          padding: '10px',
        },
      }, [
        Bold({}, search.name),
        An({
          href: adminPageURL('gh_contacts', {
            saved_search: search.id,
          }),
        }, `${ formatNumber(search.count) }`),
      ])))

    })

  }

  const ReviewPlease = () => {
    return Div({ style: { padding: '1em' }, id: 'dash-review' }, morph => {
      return Groundhogg.components.ReviewBeg({})
    })
  }

  const Widgets = Groundhogg.createRegistry()

  if ( ! Groundhogg.isWhiteLabeled ) {

    if ( ! Groundhogg.notices.isDismissed( 'review-please' ) && userHasCap( 'install_plugins' ) ) {
      Widgets.add('review-please', {
        name  : '⭐⭐⭐⭐⭐',
        col   : 3,
        render: ReviewPlease,
      })
    }

    Widgets.add('links', {
      name  : __('Helpful Links', 'groundhogg'),
      cap   : '',
      col   : 3,
      render: () => {

        let links1 = [
          [
            'Groundhogg',
            'https://groundhogg.io',
          ],
          [
            'HollerBox',
            'https://hollerwp.com',
          ],
          [
            'MailHawk',
            'https://mailhawk.io',
          ],
          [
            'Adrian Tobey',
            'https://adriantobey.com',
          ],
        ].map(([text, href]) => ( [
          Img({ src: `https://www.google.com/s2/favicons?domain=${ ( new URL(href) ).hostname }` }),
          text,
          href,
        ] ))

        let links2 = [
          [
            'welcome-learn-more',
            __('Learn', 'groundhogg'),
            'https://groundhogg.io/events/',
          ],
          [
            'media-document',
            __('Documentation', 'groundhogg'),
            'https://groundhogg.io/documentation/',
          ],
          [
            'sos',
            __('Get Help', 'groundhogg'),
            adminPageURL('gh_help'),
          ],
          [
            'admin-site',
            __('Support Group', 'groundhogg'),
            'https://facebook.com/groups/groundhoggwp/',
          ],
          [
            'admin-users',
            __('My Account', 'groundhogg'),
            'https://groundhogg.io/account/',
          ],
        ].map(([icon, text, href]) => ( [
          Dashicon(icon),
          text,
          href,
        ] ))

        let socials = [
          [
            'youtube',
            __('YouTube'),
            'https://www.youtube.com/Groundhogg',
          ],
          [
            'twitter',
            __('𝕏 (Twitter)'),
            'https://twitter.com/groundhoggwp',
          ],
          [
            'facebook',
            __('Facebook'),
            'https://www.facebook.com/groups/groundhoggwp/',
          ],
          [
            'instagram',
            __('Instagram'),
            'https://www.instagram.com/groundhoggwp/',
          ],
          [
            'wordpress',
            __('WordPress.org'),
            'https://wordpress.org/plugins/groundhogg/',
          ],
          [
            'linkedin',
            __('LinkedIn'),
            'https://www.linkedin.com/company/groundhogg/',
          ],
        ].map(([icon, text, href]) => ( [
          Img({
            src   : `${ Groundhogg.assets.images }/social-icons/brand-boxed/${ icon }.png`,
            height: '16',
            width : '16',
          }),
          text,
          href,
        ] ))

        const makeLink = ([icon, text, href]) => An({
          href,
          target: '_blank',
        }, Span({ className: 'display-flex align-center gap-5' }, [
          icon,
          text,
        ]))
        const makeLinks = links => links.map(makeLink)

        return Div({
          className     : 'inside display-flex gap-20',
          dataUtmContent: 'helpful-links',
        }, [
          Nav({ className: 'display-flex column gap-10' }, [
            `<b>${ __('Resources', 'groundhogg') }</b>`,
            ...makeLinks(links2),
          ]),
          Nav({ className: 'display-flex column gap-10' }, [
            `<b>${ __('Our Sites', 'groundhogg') }</b>`,
            ...makeLinks(links1),
          ]),
          Nav({ className: 'display-flex column gap-10' }, [
            `<b>${ __('Follow Us', 'groundhogg') }</b>`,
            ...makeLinks(socials),
          ]),
        ])
      },
    })

    Widgets.add('news', {
      name  : __('News', 'groundhogg'),
      col   : 3,
      render: News,
    })
  }

  Widgets.add('checklist', {
    name    : __('Quickstart Checklist', 'groundhogg'),
    col     : 1,
    feedback: true,
    render  : QuickStart,
  })

  Widgets.add('recommendations', {
    name    : __('Recommendations', 'groundhogg'),
    col     : 1,
    feedback: true,
    render  : Recommendations,
  })

  if ( userHasCap('view_reports') ) {
    Widgets.add('summary', {
      name  : __('Summary', 'groundhogg'),
      col   : 2,
      render: Summary,
    })
  } else {
    Widgets.add('subscribers', {
      name  : __('Recent Subscribers', 'groundhogg'),
      col   : 2,
      render: Subscribers,
    })
  }

  if ( userHasCap('schedule_broadcasts') ) {
    Widgets.add('broadcasts', {
      name  : __('Recent Broadcasts', 'groundhogg'),
      col   : 2,
      render: Broadcasts,
    })
  }

  Widgets.add('searches', {
    name  : __('Searches', 'groundhogg'),
    col   : 1,
    render: Searches,
  })

  /**
   * The contacts that have replied and haven't been read, the last reply of each. A click opens the conversation
   * in a panel, which is when what was received is read. Whatever reads it, the panel or the contact's
   * messages, says so with a `messagesread` event on the window, and it's not in the list anymore.
   */
  const UnreadMessages = (() => {

    const SCOPE_KEY = 'gh_unread_messages_scope'

    let stored = ''

    try {
      stored = localStorage.getItem(SCOPE_KEY)
    }
    catch (e) {
      // no storage, it's the default
    }

    const State = Groundhogg.createState({
      loaded  : false,
      loading : false,
      items   : [],
      has_more: false,
      scope   : stored === 'all' ? 'all' : 'mine',
    })

    let morphWidget = () => {}

    const load = () => {
      State.set({ loading: true })

      return get(`${ Groundhogg.api.routes.v4.messages }/unread`, {
        scope: State.scope,
        limit: 10,
      }).then(r => State.set({
        loaded  : true,
        loading : false,
        items   : r.items,
        has_more: r.has_more,
      })).catch(() => State.set({
        loaded : true,
        loading: false,
      }))
    }

    window.addEventListener('messagesread', () => load().then(() => morphWidget()))

    const Row = ({ contact, unread, latest }) => {

      const from = latest.data.from_address

      return Div({
        // with an id it's the same row when it's morphed. Without one an element that's there is reused, without what it does
        id       : `unread-message-${ contact.ID }`,
        className: 'unread-message',
        tabindex : 0,
        role     : 'button',
        onClick  : () => Groundhogg.MessagesSidebar({ contact }),
        onKeydown: e => {
          if (e.key === 'Enter' || e.key === ' ') {
            e.preventDefault()
            e.currentTarget.click()
          }
        },
      }, [
        Img({
          className: 'unread-message-avatar',
          src      : contact.avatar,
          alt      : '',
        }),
        Div({ className: 'unread-message-details' }, [
          Div({ className: 'unread-message-top display-flex gap-10 align-center' }, [
            Bold({ className: 'unread-message-name' }, escHTML(contact.name)),
            unread > 1 ? Span({ className: 'pill orange' }, String(unread)) : null,
            Span({ className: 'unread-message-time' }, `<abbr title="${ formatDateTime(latest.timestamp * 1000) }">${ latest.i18n.time_diff }</abbr>`),
          ]),
          Div({ className: 'unread-message-subject' }, escHTML(latest.data.subject || __('(no subject)', 'groundhogg'))),
          Div({ className: 'unread-message-preview' }, escHTML(latest.preview)),
          // it's from the contact, unless it's from an address that isn't theirs
          from && from.toLowerCase() !== contact.email.toLowerCase() ? Div({ className: 'unread-message-from' }, sprintf(__('From %s', 'groundhogg'), escHTML(from))) : null,
        ]),
      ])
    }

    return () => Div({
      id       : 'unread-messages',
      className: 'unread-messages',
    }, morph => {

      morphWidget = morph

      if (!State.loaded && !State.loading) {
        load().then(() => morph())
      }

      const setScope = scope => {

        State.set({ scope })

        try {
          localStorage.setItem(SCOPE_KEY, scope)
        }
        catch (e) {
          // it's the default next time
        }

        load().then(() => morph())
        morph()
      }

      // nothing arrives to be unread while this is true, so "caught up" would be misleading
      const { active = false, has_license = false } = Groundhogg.filters.messages_inbox || {}
      const receiving = active && has_license

      return Fragment([
        Groundhogg.MessagesInboxNotice(),

        Div({ className: 'unread-messages-toolbar display-flex gap-10 align-center' }, [
          // pills, the one that's on is bold. Like the ones for tasks
          ...[ [ 'mine', __('Mine', 'groundhogg') ], [ 'all', __('All', 'groundhogg') ] ].map(([ scope, text ]) => Span({
            id       : `unread-messages-${ scope }`,
            className: `pill colorless clickable ${ State.scope === scope ? 'bold active' : '' }`,
            role     : 'button',
            tabindex : 0,
            onClick  : () => setScope(scope),
            onKeydown: e => {
              if (e.key === 'Enter' || e.key === ' ') {
                e.preventDefault()
                setScope(scope)
              }
            },
          }, text)),
          Button({
            id       : 'refresh-unread-messages',
            className: 'gh-button secondary text icon',
            style    : { marginLeft: 'auto' },
            onClick  : () => load().then(() => morph()),
          }, Dashicon('update-alt')),
        ]),
        !State.loaded ? Skeleton({
          cellAttributes: { style: { height: '60px', borderRadius: '8px' } },
          className     : 'display-grid gap-10',
        }, [ 'full', 'full', 'full' ]) : Div({ className: 'unread-messages-list' }, [
          ...State.items.map(Row),
          State.items.length === 0 && receiving ? Pg({ className: 'unread-messages-empty' }, __('You\'re all caught up! 🥳', 'groundhogg')) : null,
          State.has_more ? Pg({ className: 'unread-messages-more' }, __('And more...', 'groundhogg')) : null,
        ]),
      ])
    })
  })()

  if (userHasCap('view_contacts')) {
    Widgets.add('replies', {
      name  : __('Replies', 'groundhogg'),
      col   : 2,
      render: UnreadMessages,
    })
  }

  if (userHasCap('view_tasks')) {
    Widgets.add('tasks', {
      name    : __('My Tasks', 'groundhogg'),
      col     : 2,
      feedback: true,
      render  : () => Groundhogg.ObjectTasks({
        title: false,
        style: {
          maxHeight: '500px',
          overflow : 'auto',
        },
      }),
    })
  }

  $(() => {
    morphDashboard()
    document.getElementById('wpbody-content').prepend( Header() )
  })

  Groundhogg.dashboard = {
    Widgets,
  }

} )(jQuery)
