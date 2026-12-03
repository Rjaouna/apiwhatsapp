import { all, date, direction, emptyRow, eventName, number, one, row, badge } from './ui.js';

const palette = ['#3569bf', '#087361', '#7959ad', '#506c8c', '#b57b27', '#5f7799', '#b05d6a', '#468799'];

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
        for (const [key, value] of Object.entries(values)) {
            const indicator = one('[data-health="' + key + '"]');
            if (key === 'configuration') {
                indicator.replaceChildren(badge(t.configProblems.length ? 'pending' : (t.lastTest?.ok ? 'success' : 'processing'), value));
            } else {
                indicator.textContent = value;
            }
        }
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
                label: title, data: values, backgroundColor: type === 'doughnut' ? rows.map((_, i) => palette[i % palette.length]) : '#7b9ed7',
                borderColor: type === 'doughnut' ? '#fff' : palette[0], borderRadius: type === 'bar' ? 4 : 0, tension: .28,
            }], key !== 'apiErrors' && type === 'bar');
        }
    }

    activity() {
        if (!this.data) return;
        const rows = this.hourly ? this.data.hourly : this.data.daily;
        one('[data-chart-range]').textContent = this.hourly ? 'Répartition par heure locale' : 'Comparaison des volumes par jour';
        one('[data-chart-empty]').hidden = rows.some(item => +item.inbound || +item.outbound);
        this.chart('activity', this.hourly ? 'bar' : 'line', rows.map(item => this.hourly ? item.label : item.label.slice(5)), [
            { label: 'Reçus', data: rows.map(item => +item.inbound), borderColor: palette[0], backgroundColor: this.hourly ? '#7b9ed7' : '#3569bf18', fill: !this.hourly, borderRadius: 4, tension: .32 },
            { label: 'Envoyés', data: rows.map(item => +item.outbound), borderColor: palette[1], backgroundColor: this.hourly ? '#50a895' : '#08736115', fill: !this.hourly, borderRadius: 4, tension: .32 },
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

