(() => {
    const container = document.querySelector('[data-revenue-url]');
    const from = document.querySelector('#fromDate');
    const to = document.querySelector('#toDate');
    const status = document.querySelector('#revenueStatus');
    const canvas = document.querySelector('#revenueChart');
    const amount = new Intl.NumberFormat('vi-VN');
    let request;
    let chart;

    async function refresh() {
        request?.abort();
        chart?.destroy();
        chart = null;
        canvas.parentElement.hidden = true;
        status.hidden = false;

        if (!from.value || !to.value || from.value > to.value) {
            status.textContent = 'Chọn khoảng ngày hợp lệ.';
            return;
        }

        status.textContent = 'Đang tải doanh thu…';
        const url = new URL(container.dataset.revenueUrl);
        url.search = new URLSearchParams({ fromDate: from.value, toDate: to.value });
        const activeRequest = new AbortController();
        request = activeRequest;

        try {
            const response = await fetch(url, { headers: { Accept: 'application/json' }, signal: activeRequest.signal });
            const result = await response.json();
            if (!response.ok || !result.success) {
                status.textContent = response.status === 422 ? 'Khoảng ngày không hợp lệ hoặc vượt quá 365 ngày.' : 'Không tải được doanh thu.';
                return;
            }
            if (!result.data.some(day => day.revenue !== 0)) {
                status.textContent = 'Không có doanh thu trong khoảng ngày đã chọn.';
                return;
            }
            if (typeof Chart !== 'function') {
                status.textContent = 'Không tải được biểu đồ.';
                return;
            }

            canvas.parentElement.hidden = false;
            const gradient = canvas.getContext('2d').createLinearGradient(0, 0, 0, 320);
            gradient.addColorStop(0, 'rgba(74, 144, 226, .3)');
            gradient.addColorStop(1, 'rgba(74, 144, 226, .02)');
            chart = new Chart(canvas, {
                type: 'line',
                data: {
                    labels: result.data.map(day => day.date),
                    datasets: [{
                        label: 'Doanh thu',
                        data: result.data.map(day => day.revenue),
                        backgroundColor: gradient,
                        borderColor: '#3578bf',
                        fill: true,
                        tension: .3,
                        pointRadius: 3,
                    }],
                },
                options: {
                    locale: 'vi-VN',
                    animation: !window.matchMedia('(prefers-reduced-motion: reduce)').matches,
                    responsive: true,
                    maintainAspectRatio: false,
                    scales: { y: { beginAtZero: true } },
                    plugins: {
                        legend: { display: false },
                        tooltip: { callbacks: { label: item => amount.format(item.parsed.y) + ' ₫' } },
                    },
                },
            });
            status.hidden = true;
        } catch (error) {
            if (error.name !== 'AbortError') {
                canvas.parentElement.hidden = true;
                status.textContent = 'Không tải được biểu đồ doanh thu.';
            }
        }
    }

    [from, to].forEach(field => field.addEventListener('change', refresh));
    refresh();
})();
