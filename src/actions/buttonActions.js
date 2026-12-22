import Http from '../lib/http'
import helper from '../utils/helper'
import eventHandler from '../lib/eventHandler'
import Clipboard from '../lib/clipboard'
import '../css/clipboard.scss';

const buttonHandler = (event, type) => {
    let element = event.target.closest('button');
    if (!element || element.disabled) return;
    event.stopPropagation();
    event.preventDefault();
    let url = element.getAttribute("path");
    let row, data = {};
    let removeRow = true;
    if (element.getAttribute("id") == "download-action-button") {
        helper.loop(helper.getCounters);
        helper.setContentTableType("search-results");
    }
    const recentRow = element.closest('.table-row')
    if (element.id === 'external-action-button') {
        const link = recentRow && recentRow.dataset.link
        if (link) {
            try {
                const url = new URL(link)
                if (url.protocol === 'http:' || url.protocol === 'https:') {
                    window.open(link, '_blank', 'noopener,noreferrer')
                }
            } catch (_) {
                return
            }
        }
        return
    }
    if (element.id === 'play-action-button') {
        const link = recentRow && recentRow.dataset.link
        const select = recentRow && recentRow.querySelector('.recent-profile-select')
        if (!link) return
        const ytdl = document.querySelector('.ytdl-link')
        if (ytdl) ytdl.click()
        window.setTimeout(() => {
            const input = document.querySelector('#text-input-value')
            if (input) {
                input.value = link
                input.dispatchEvent(new Event('input', { bubbles: true }))
            }
            const profile = document.querySelector('#select-value-profile')
            if (profile && select) {
                profile.value = select.value
                profile.dispatchEvent(new Event('change', { bubbles: true }))
            }
            helper.info(helper.t('URL and profile loaded. Adjust options and start the download.'))
        }, 0)
        return
    }
    if (row = element.closest('.table-row[data-link]:not([data-gid])')) {
        if (element.classList.contains('icon-clipboard')) {
            const clippy = new Clipboard(element, row.dataset.link);
            clippy.Copy();
            return;
        }
        data['text-input-value'] = row.dataset.link;
    } else {
        row = element.closest('.table-row')
        data = row.dataset;
        if (!data.gid) {
            console.log("gid is not set!");
        }
    }
    data['url'] = data["text-input-value"]
    delete data["text-input-value"]
    element.disabled = true;
    helper.httpClient(url).setErrorHandler(function (xhr, textStatus, error) {
        helper.error(helper.t("Download request failed"));
        element.disabled = false;
    }).setHandler(function (data) {
        element.disabled = false;
        if (data.hasOwnProperty('error')) {
            helper.error(data['error']);
            return;
        }
        if (data.hasOwnProperty('result')) {
            helper.message(helper.t('Success: {result}').replace('{result}', data['result']));
        }
        if (data.hasOwnProperty('message')) {
            helper.message(data.message);
        }
        if (row && removeRow)
            row.remove();
    }).setData(data).send();

}
export default {
    run: function () {
        eventHandler.add("click", "#ncdownloader-table-wrapper", ".table-cell-action-item .button-container button", e => buttonHandler(e, ''));
        eventHandler.add("click", "#ncdownloader-table-wrapper", ".table-row button.icon-clipboard", function (e) {
            let element = e.target;
            const clippy = new Clipboard(element);
            clippy.Copy();
        });
    }
}