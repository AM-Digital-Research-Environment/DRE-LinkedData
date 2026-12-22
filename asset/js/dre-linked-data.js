/*
 * DRE Linked Data — runs the page block's SPARQL form in place.
 *
 * Without this script the form still works: it sends the query to the
 * endpoint with GET, and the browser shows the raw results. With it, the query
 * is POSTed (no URL length limit), the results appear under the form as a
 * table, and the example picker and the downloads appear.
 *
 * The results region follows the DRE asynchronous-state contract (DRE-theme
 * docs/DESIGN-INTEGRATION.md, "Asynchronous states"): one persistent status
 * node announces every outcome, aria-busy is true only while a query runs, an
 * error offers "Try again", and an unavailable endpoint gets a quiet message
 * with no retry. Technical detail (HTTP status, response body) goes to the
 * console. One deliberate exception: when the endpoint rejects the query
 * itself (400), its message is shown, since it is about what the visitor wrote
 * and is the only way to find the mistake.
 *
 * A download is not a new result: it leaves the results region (and its
 * state) as it is, and reports its progress and any failure through the same
 * status node, mirrored in a visible note beside the buttons because that node
 * is visually hidden.
 *
 * Every value from the endpoint is written as text; only http(s) IRIs become
 * links.
 */
(() => {
    'use strict';

    /** Rows drawn in the page; the downloads carry all of them. */
    const MAX_ROWS = 500;
    const ACCEPT = 'application/sparql-results+json, text/turtle;q=0.9';
    /** XSD numeric datatypes, set in tabular figures and aligned to the end. */
    const NUMERIC = /^http:\/\/www\.w3\.org\/2001\/XMLSchema#(integer|decimal|double|float|long|int|short|byte|nonNegativeInteger|positiveInteger|nonPositiveInteger|negativeInteger|unsignedLong|unsignedInt|unsignedShort|unsignedByte)$/;

    const format = (template, values) =>
        String(template).replace(/\{(\w+)\}/g, (match, key) => (key in values ? String(values[key]) : match));

    const element = (tag, className, text) => {
        const node = document.createElement(tag);
        if (className) {
            node.className = className;
        }
        if (text != null) {
            node.textContent = text;
        }
        return node;
    };

    function setUp(panel) {
        const form = panel.querySelector('form');
        const editor = form?.elements.namedItem('query');
        const status = panel.querySelector('.dre-ld__status');
        const results = panel.querySelector('.dre-ld__results');
        if (!form || !editor || !status || !results) {
            return;
        }
        let labels = {};
        try {
            labels = JSON.parse(panel.dataset.labels || '{}');
        } catch {
            labels = {};
        }
        const endpoint = form.getAttribute('action');
        const numbers = new Intl.NumberFormat(document.documentElement.lang || 'en');
        const note = panel.querySelector('.dre-ld__download-note');
        // Focus moves here from "Try again", which the next state replaces.
        results.tabIndex = -1;
        // A query and a download each cancel their own predecessor, never the
        // other: a download must not leave a running query's spinner behind.
        let query = null;
        let saving = null;

        const select = panel.querySelector('.dre-ld__select');
        if (select) {
            select.closest('[hidden]')?.removeAttribute('hidden');
            select.addEventListener('change', () => {
                editor.value = select.selectedOptions[0]?.dataset.query ?? editor.value;
            });
        }

        // ── The states of the results region ──────────────────────────────

        // The download note mirrors what the status node says about a
        // download; an empty message hides it.
        const tell = (message) => {
            status.textContent = message;
            if (note) {
                note.textContent = message;
                note.hidden = message === '';
            }
        };

        const settle = (state, message, children) => {
            if (note) {
                note.hidden = true;
                note.textContent = '';
            }
            results.setAttribute('aria-busy', state === 'loading' ? 'true' : 'false');
            results.dataset.state = state;
            if (children) {
                results.replaceChildren(...children);
                results.hidden = false;
            } else {
                results.replaceChildren();
                results.hidden = true;
            }
            status.textContent = message;
        };

        // A result: a visible summary over a box that scrolls in both
        // directions, so a wide or long result never stretches the page.
        const ready = (message, content) => {
            const scroll = element('div', 'dre-ld__results-scroll');
            scroll.tabIndex = 0;
            scroll.setAttribute('role', 'group');
            scroll.setAttribute('aria-label', message);
            scroll.append(content);
            settle('ready', message, [element('p', 'dre-ld__summary', message), scroll]);
        };

        const loading = () => {
            const box = element('div', 'dre-ld__loading');
            box.setAttribute('aria-hidden', 'true');
            box.append(element('span', 'dre-ld__spinner'), element('span', null, labels.loading));
            settle('loading', labels.loading, [box]);
        };

        const notice = (state, message, detail, retry) => {
            const box = element('div', `dre-ld__state dre-ld__state--${state}`);
            box.append(element('p', null, message));
            if (detail) {
                box.append(element('pre', 'dre-ld__state-detail', detail));
            }
            if (retry) {
                const button = element('button', 'btn--secondary dre-ld__button', labels.retry);
                button.type = 'button';
                button.addEventListener('click', () => {
                    button.disabled = true;
                    retry();
                    results.focus({ preventScroll: true });
                });
                box.append(button);
            }
            settle(state, detail ? `${message} ${detail}` : message, [box]);
        };

        // What a failed response means for the visitor. `message` is null when
        // there is nothing more specific to say than the caller's own label.
        const failure = (response, body) => {
            console.warn(`DRE Linked Data: the SPARQL endpoint answered HTTP ${response.status}.`, body);
            if (response.status === 400) {
                // Oxigraph's message about the query is its first line.
                return { state: 'error', message: labels.invalid, detail: body.split('\n', 1)[0].slice(0, 300) };
            }
            if (response.status === 429) {
                return { state: 'error', message: labels.busy, retry: true };
            }
            if ([502, 503, 504].includes(response.status)) {
                return { state: 'unavailable', message: labels.unavailable };
            }
            return { state: 'error', message: null, retry: true };
        };

        // A failed query response, as the state the visitor should see.
        const fail = (response, body, retry) => {
            const reason = failure(response, body);
            notice(reason.state, reason.message ?? labels.error, reason.detail, reason.retry ? retry : null);
        };

        const unreachable = (error, retry) => {
            if (error.name === 'AbortError') {
                return;
            }
            console.warn('DRE Linked Data: the SPARQL endpoint could not be reached.', error);
            notice('error', labels.error, null, retry);
        };

        // ── Requests ──────────────────────────────────────────────────────

        const send = (accept, signal) => fetch(endpoint, {
            method: 'POST',
            headers: { Accept: accept, 'Content-Type': 'application/x-www-form-urlencoded' },
            body: new URLSearchParams({ query: editor.value }),
            signal,
        });

        const isNumeric = (term) => NUMERIC.test(term?.datatype ?? '');

        const cell = (term) => {
            const td = document.createElement('td');
            if (!term) {
                return td;
            }
            if (term.type === 'uri' && /^https?:\/\//i.test(term.value)) {
                const link = element('a', null, term.value);
                link.href = term.value;
                td.append(link);
            } else if (term.type === 'bnode') {
                td.textContent = `_:${term.value}`;
            } else {
                td.textContent = term.value;
                if (isNumeric(term)) {
                    td.className = 'dre-ld__numeric';
                }
                if (term['xml:lang']) {
                    td.lang = term['xml:lang'];
                }
            }
            return td;
        };

        const table = (vars, bindings) => {
            const rows = bindings.slice(0, MAX_ROWS);
            const node = element('table', 'dre-ld__table');
            const head = node.createTHead().insertRow();
            for (const name of vars) {
                const th = element('th', null, `?${name}`);
                th.scope = 'col';
                // Over its figures; a column that mixes them with text reads from the start.
                const terms = rows.map((binding) => binding[name]).filter(Boolean);
                if (terms.length > 0 && terms.every(isNumeric)) {
                    th.className = 'dre-ld__numeric';
                }
                head.append(th);
            }
            const body = node.createTBody();
            for (const binding of rows) {
                const row = body.insertRow();
                for (const name of vars) {
                    row.append(cell(binding[name]));
                }
            }
            return node;
        };

        const run = async () => {
            loading();
            query?.abort();
            query = new AbortController();
            const started = performance.now();
            let response;
            let body;
            try {
                response = await send(ACCEPT, query.signal);
                body = await response.text();
            } catch (error) {
                unreachable(error, run);
                return;
            }
            if (!response.ok) {
                fail(response, body, run);
                return;
            }
            const seconds = ((performance.now() - started) / 1000).toFixed(1);
            if (!(response.headers.get('Content-Type') || '').includes('sparql-results+json')) {
                ready(labels.graph, element('pre', 'dre-ld__code', body));
                return;
            }
            let data;
            try {
                data = JSON.parse(body);
            } catch (error) {
                // An error after the first rows (a SERVICE call that fails, a
                // request cut at its time limit) arrives inside a 200.
                console.warn('DRE Linked Data: the SPARQL results are incomplete.', error);
                notice('error', labels.incomplete, null, run);
                return;
            }
            if (typeof data.boolean === 'boolean') {
                notice('ready', data.boolean ? labels.true : labels.false);
                return;
            }
            const vars = data.head?.vars ?? [];
            const bindings = data.results?.bindings ?? [];
            if (bindings.length === 0) {
                notice('empty', labels.empty);
                return;
            }
            const count = numbers.format(bindings.length);
            ready(bindings.length > MAX_ROWS
                ? format(labels.truncated, { shown: numbers.format(MAX_ROWS), count })
                : format(bindings.length === 1 ? labels.result : labels.results, { count, seconds }), table(vars, bindings));
        };

        // The results stay as they are: only the status node (and the note
        // that mirrors it) speaks about a download. A CONSTRUCT or DESCRIBE
        // query returns a graph, which has no CSV or JSON results form: the
        // endpoint may answer in Turtle instead, and the file is named after
        // what came back.
        const download = async (type) => {
            saving?.abort();
            const request = new AbortController();
            saving = request;
            tell(labels.preparing);
            let blob;
            let graph;
            try {
                const response = await send(`${type}, text/turtle;q=0.5`, request.signal);
                if (!response.ok) {
                    const reason = failure(response, await response.text());
                    const message = reason.message ?? labels.downloadError;
                    tell(reason.detail ? `${message} ${reason.detail}` : message);
                    return;
                }
                graph = (response.headers.get('Content-Type') || '').includes('text/turtle');
                // The body can still fail after the headers arrived (a dropped
                // connection, a request cut at its time limit).
                blob = await response.blob();
            } catch (error) {
                if (error.name !== 'AbortError') {
                    console.warn('DRE Linked Data: the download failed.', error);
                    tell(labels.downloadError);
                }
                return;
            }
            const url = URL.createObjectURL(blob);
            const link = element('a');
            link.href = url;
            link.download = `query-results.${graph ? 'ttl' : type === 'text/csv' ? 'csv' : 'json'}`;
            document.body.append(link);
            link.click();
            link.remove();
            setTimeout(() => URL.revokeObjectURL(url), 0);
            tell(graph ? labels.downloadedGraph : labels.downloaded);
        };

        form.addEventListener('submit', (event) => {
            event.preventDefault();
            run();
        });
        for (const button of panel.querySelectorAll('[data-download]')) {
            button.hidden = false;
            button.addEventListener('click', () => download(button.dataset.download));
        }
    }

    const start = () => document.querySelectorAll('[data-dre-ld-sparql]').forEach(setUp);
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', start);
    } else {
        start();
    }
})();
