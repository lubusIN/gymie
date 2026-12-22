(() => {
    const hexToRgba = (color, alpha) => {
        if (typeof color !== 'string') {
            return `rgba(148, 163, 184, ${alpha})`;
        }

        const hex = color.trim().replace('#', '');

        if (/^[0-9a-f]{6}$/i.test(hex)) {
            const r = parseInt(hex.slice(0, 2), 16);
            const g = parseInt(hex.slice(2, 4), 16);
            const b = parseInt(hex.slice(4, 6), 16);

            return `rgba(${r}, ${g}, ${b}, ${alpha})`;
        }

        return color;
    };

    const cashflowPlugin = {
        id: 'gymieCashflow',

        beforeDatasetDraw(chart, args) {
            const config = chart.config.options?.plugins?.gymieCashflow;

            if (!config?.areaGradient || !chart.chartArea) {
                return;
            }

            const dataset = chart.data.datasets[args.index];

            if (!dataset || typeof dataset.borderColor !== 'string') {
                return;
            }

            const { ctx, chartArea, scales } = chart;
            const zeroY = scales?.y ? scales.y.getPixelForValue(0) : chartArea.bottom;
            const baselineY = Math.min(Math.max(zeroY, chartArea.top), chartArea.bottom);
            const gradient = ctx.createLinearGradient(0, chartArea.top, 0, baselineY);
            gradient.addColorStop(0, hexToRgba(dataset.borderColor, 0.12));
            gradient.addColorStop(1, hexToRgba(dataset.borderColor, 0));

            dataset.backgroundColor = gradient;
        },

        afterDatasetsDraw(chart) {
            const config = chart.config.options?.plugins?.gymieCashflow;

            if (!config?.crosshair || !chart.chartArea) {
                return;
            }

            const activeElements = chart.tooltip?.getActiveElements?.() ?? [];

            if (!activeElements.length) {
                return;
            }

            const x = activeElements[0]?.element?.x;

            if (typeof x !== 'number') {
                return;
            }

            const { ctx, chartArea } = chart;

            ctx.save();
            ctx.beginPath();
            ctx.moveTo(x, chartArea.top);
            ctx.lineTo(x, chartArea.bottom);
            ctx.lineWidth = 1;
            ctx.strokeStyle = 'rgba(148, 163, 184, 0.45)';
            ctx.stroke();
            ctx.restore();
        },
    };

    window.filamentChartJsPlugins ??= [];
    window.filamentChartJsPlugins.push(cashflowPlugin);

    window.gymieCashflowTooltip = (context, currencySymbol) => {
        const { chart, tooltip } = context;
        const container = chart.canvas?.parentNode;

        if (!container) {
            return;
        }

        if (getComputedStyle(container).position === 'static') {
            container.style.position = 'relative';
        }

        let el = container.querySelector('[data-gymie-cashflow-tooltip]');

        if (!el) {
            el = document.createElement('div');
            el.dataset.gymieCashflowTooltip = 'true';
            el.className = 'gymie-cashflow-tooltip';
            el.style.opacity = '0';
            container.appendChild(el);
        }

        if (tooltip.opacity === 0) {
            el.style.opacity = '0';

            return;
        }

        const title = tooltip.title?.[0] ?? '';
        const dataPoints = tooltip.dataPoints ?? [];

        el.replaceChildren();

        const titleEl = document.createElement('div');
        titleEl.className = 'mb-1.5 font-medium text-gray-950 dark:text-white';
        titleEl.textContent = title;
        el.appendChild(titleEl);

        const listEl = document.createElement('div');
        listEl.className = 'flex flex-col gap-1';

        for (const point of dataPoints) {
            const color = point.dataset?.borderColor ?? '#157573';
            const label = point.dataset?.label ?? '';
            const rawValue = Number(point.parsed?.y ?? 0);
            const formatted = currencySymbol + rawValue.toLocaleString(undefined, {
                minimumFractionDigits: 0,
                maximumFractionDigits: 2,
            });

            const rowEl = document.createElement('div');
            rowEl.className = 'flex items-center justify-between gap-4';

            const labelGroupEl = document.createElement('span');
            labelGroupEl.className = 'flex items-center gap-2 text-gray-600 dark:text-gray-300';

            const dotEl = document.createElement('span');
            dotEl.className = 'h-2 w-2 shrink-0 rounded-full';
            dotEl.style.backgroundColor = color;

            const labelTextEl = document.createElement('span');
            labelTextEl.textContent = label;

            labelGroupEl.appendChild(dotEl);
            labelGroupEl.appendChild(labelTextEl);

            const valueEl = document.createElement('span');
            valueEl.className = 'font-medium tabular-nums text-gray-950 dark:text-white';
            valueEl.textContent = formatted;

            rowEl.appendChild(labelGroupEl);
            rowEl.appendChild(valueEl);
            listEl.appendChild(rowEl);
        }

        el.appendChild(listEl);

        el.style.opacity = '1';

        const containerWidth = container.clientWidth;
        const tooltipWidth = el.offsetWidth;
        const left = Math.max(
            8,
            Math.min(tooltip.caretX + 12, containerWidth - tooltipWidth - 8),
        );
        const top = Math.max(8, tooltip.caretY - el.offsetHeight / 2);

        el.style.left = `${left}px`;
        el.style.top = `${top}px`;
    };
})();
