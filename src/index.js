import helper from './utils/helper'
import eventHandler from './lib/eventHandler'
import { translate as t } from '@nextcloud/l10n'
import updatePage from './actions/updatePage'
import buttonActions from './actions/buttonActions'
import './css/style.scss'
import './css/support-notice.scss'
import './support-notice'
import './css/table.scss'
import { createApp } from 'vue'
import App from './App'
import { delegate } from 'tippy.js'
import 'tippy.js/dist/tippy.css'
import settingsBar from './settingsBar'

const APP_ID = 'mediafetch'
const basePath = `/apps/${APP_ID}`
const navigationOpenClass = 'mediafetch-navigation-open'

window.addEventListener('DOMContentLoaded', function () {
    helper.showErrors('[data-error-message]')
    updatePage.run()
    buttonActions.run()

    const container = 'ncdownloader-form-wrapper'
    const dataContainerID = 'app-settings-data'
    const app = createApp(App)
    const bar = createApp(settingsBar)
    const dataContainer = document.getElementById(dataContainerID)

    const showStartupError = (error) => {
        console.error('[MediaFetch] Startup failed:', error)
        const target = document.getElementById(container)
        if (!target) return
        const message = document.createElement('p')
        message.className = 'mediafetch-startup-error'
        message.setAttribute('role', 'alert')
        message.textContent = t(APP_ID, 'MediaFetch could not load. Please reload the page and check the browser console or Nextcloud logs if this persists.')
        target.replaceChildren(message)
    }

    let values
    try {
        const settings = dataContainer?.getAttribute('data-settings')
        const searchSites = dataContainer?.getAttribute('data-search-sites')
        values = {
            settings: JSON.parse(settings),
            search_sites: JSON.parse(searchSites),
        }
        if (!values.settings || typeof values.settings !== 'object' ||
            !Array.isArray(values.search_sites)) {
            throw new Error('Invalid app configuration or search providers')
        }
        bar.provide('settings', values.settings)
        bar.mount('#app-settings-content')
        app.provide('settings', values)
        const vm = app.mount(`#${container}`)
        helper.addVue(vm.$options.name, vm)
    } catch (error) {
        showStartupError(error)
        return
    }

    // Nextcloud 34 still renders the legacy app-navigation toggle for apps
    // using #app-navigation, but no longer wires the old Snap.js behaviour.
    // Keep the legacy markup for compatibility and handle the drawer locally.
    const navigationToggle = document.getElementById('app-navigation-toggle')
    const navigation = document.getElementById('app-navigation')

    const setNavigationOpen = (open) => {
        document.body.classList.toggle(navigationOpenClass, open)
        if (navigationToggle) {
            navigationToggle.setAttribute('aria-expanded', open ? 'true' : 'false')
        }
    }

    if (navigationToggle && navigation) {
        navigationToggle.setAttribute('aria-expanded', 'false')
        navigationToggle.setAttribute('aria-label', t(APP_ID, 'Toggle navigation'))

        navigationToggle.addEventListener('click', (event) => {
            event.preventDefault()
            event.stopPropagation()
            setNavigationOpen(!document.body.classList.contains(navigationOpenClass))
        })

        document.addEventListener('click', (event) => {
            if (!document.body.classList.contains(navigationOpenClass)) {
                return
            }
            if (!navigation.contains(event.target) && !navigationToggle.contains(event.target)) {
                setNavigationOpen(false)
            }
        })

        document.addEventListener('keydown', (event) => {
            if (event.key === 'Escape') {
                setNavigationOpen(false)
            }
        })
    }

    eventHandler.add('click', '#start-aria2', 'button', function (e) {
        const path = `${basePath}/aria2/start`
        const element = e.target
        if (element.classList.contains('notinstalled')) {
            return
        }

        const parent = element.parentElement
        const oldHtml = parent.innerHTML
        parent.innerHTML = helper.loadingTpl()
        const url = helper.generateUrl(path)

        const callback = function (parent, html, data) {
            parent.innerHTML = html
            if (!data.status) {
                if (data.error) helper.error(data.error)
                return
            }

            const button = document.querySelector('#start-aria2 button')
            const aria2 = button.getAttribute('data-aria2')
            if (!aria2) return

            if (aria2 === 'on') {
                button.setAttribute('data-aria2', 'off')
                button.textContent = t(APP_ID, 'Start Aria2')
            } else {
                button.setAttribute('data-aria2', 'on')
                button.textContent = t(APP_ID, 'Stop Aria2')
            }
        }

        helper.httpClient(url).setHandler(function (data) {
            callback(parent, oldHtml, data)
        }).send()
    })

    eventHandler.add('click', '#app-navigation', '#search-download', helper.showDownload)

    eventHandler.add('click', '#app-navigation', '.mediafetch-recent-link', function (e) {
        e.preventDefault()
        const link = e.target.closest('.mediafetch-recent-link')
        if (!link) return
        const url = link.getAttribute('data-url') || ''
        if (!url) return
        const ytdl = document.querySelector('.ytdl-link')
        if (ytdl) ytdl.click()
        window.setTimeout(() => {
            const input = document.querySelector('#text-input-value')
            if (input) {
                input.value = url
                input.dispatchEvent(new Event('input', { bubbles: true }))
            }
            const profile = link.getAttribute('data-profile')
            const select = document.querySelector('#select-value-profile')
            if (select && profile) {
                select.value = profile
                select.dispatchEvent(new Event('change', { bubbles: true }))
            }
        }, 0)
    })
    delegate('#app-ncdownloader-wrapper', { target: '[data-tippy-content]' })
})
