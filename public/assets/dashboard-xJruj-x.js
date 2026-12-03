import { all, date, direction, emptyRow, eventName, number, one, row, badge } from './ui.js';

const palette = ['#3972ef', '#168361', '#8265c8', '#54799e', '#e3a343', '#7582a4', '#bc6573', '#6089ba'];

export class Dashboard {
    constructor() {
        this.charts = new Map();
        this.hourly = false;
    }

    render(data) {
        this.data = data;
        for (const item of all('[data-kpi]')) {
            const key = item.dataset.kpi;
            const value = data.kpis[key];
            const unit = { apiRate: ' %', processing: ' ms', response: ' min' }[key] ?? '';
            item.textContent = value === null || value === undefined ? '—' : number(key === 'response' ? Number(value) / 60 : value) + unit;
            item.classList.remove('skeleton-value');
        }
        const t = data.technical;
        const values = {
            configuration: t.configProblems.length ? 'À compléter' : (t.lastTest?.ok ? 'Test réussi le ' + date(t.lastTest.date) : 'Renseignée · test à vérifier'),
            lastWebhook: date(t.lastWebhook), lastSuccess: date(t.lastSuccess),
            lastWorkerActivity: t.lastWorkerActivity ? date(t.lastWorkerActivity) : 'Activité non observée',
            queue: number(t.pending) + ' en file · ' + number(t.failed) + ' en échec',
            lastError: t.lastError ? t.lastError.endpoint + ' · ' + date(t.lastError.created_at) : 'Aucune enregistrée',
        };
        for (const [key, value] of Object.entries(values)) one('[data-health="' + key + '"]').textContent = value;
        one('[data-recent]').replaceChildren(...(data.recent.length ? data.recent.map(event => row(
            eventName(event.event_type), direction(event.direction), date(event.received_at), badge(event.status),
            event.duration_ms === null ? '—' : number(event.duration_ms) + ' ms',
        )) : [emptyRow(5, 'Aucun événement reçu.')]));
        this.activity();
        for (const [key, title, type] of [
            ['deliveries', 'Messages', 'doughnut'], ['messageTypes', 'Messages', 'bar'],
            ['apiErrors', 'Erreurs', 'line'], ['eventTypes', 'Événements', 'bar'],
        ]) {
            const rows = data[key];
            const values = rows.map(item => +item.value);
            one('[data-chart-note="' + key + '"]').hidden = values.some(Boolean);
            this.chart(key, type, rows.map(item => key === 'apiErrors' ? item.label.slice(5) : eventName(item.label)), [{
                label: title, data: values, backgroundColor: type === 'doughnut' ? rows.map((_, i) => palette[i % palette.length]) : '#6b96f5',
                borderColor: type === 'doughnut' ? '#fff' : '#3972ef', borderRadius: type === 'bar' ? 4 : 0, tension: .28,
            }], key !== 'apiErrors' && type === 'bar');
        }
    }

    activity() {
        if (!this.data) return;
        const rows = this.hourly ? this.data.hourly : this.data.daily;
        one('[data-chart-range]').textContent = this.hourly ? 'Répartition par heure locale' : 'Comparaison des volumes par jour';
        one('[data-chart-empty]').hidden = rows.some(item => +item.inbound || +item.outbound);
        this.chart('activity', this.hourly ? 'bar' : 'line', rows.map(item => this.hourly ? item.label : item.label.slice(5)), [
            { label: 'Reçus', data: rows.map(item => +item.inbound), borderColor: '#3972ef', backgroundColor: this.hourly ? '#6b96f5' : '#3972ef18', fill: !this.hourly, borderRadius: 4, tension: .32 },
            { label: 'Envoyés', data: rows.map(item => +item.outbound), borderColor: '#168361', backgroundColor: this.hourly ? '#5cba9a' : '#16836112', fill: !this.hourly, borderRadius: 4, tension: .32 },
        ]);
        for (const button of all('[data-command^="chart-"]')) {
            const selected = this.hourly ? button.dataset.command === 'chart-hour' : button.dataset.command === 'chart-day';
            button.classList.toggle('selected', selected);
            button.setAttribute('aria-pressed', String(selected));
        }
    }

    chart(key, type, labels, datasets, horizontal = false) {
        if (!window.Chart) return;
        this.charts.get(key)?.destroy();
        const canvas = one('[data-chart="' + key + '"]');
        const options = {
            maintainAspectRatio: false, animation: false, indexAxis: horizontal ? 'y' : 'x',
            plugins: { legend: { display: type === 'doughnut', position: 'bottom', labels: { color: '#52617a', usePointStyle: true, font: { size: 12 } } } },
        };
        if (type !== 'doughnut') {
            options.scales = {
                x: { grid: { display: horizontal, color: '#eaf0f8' }, ticks: { color: '#52617a', maxTicksLimit: 12, precision: horizontal ? 0 : undefined } },
                y: { beginAtZero: true, suggestedMax: 4, grid: { color: '#eaf0f8', display: !horizontal }, ticks: { color: '#52617a', precision: horizontal ? undefined : 0 } },
            };
        }
        this.charts.set(key, new window.Chart(canvas, { type, data: { labels, datasets }, options }));
    }

    destroy() {
        for (const chart of this.charts.values()) chart.destroy();
    }
}

