// Ask before submitting forms marked with data-confirm.
document.addEventListener('submit', function (event) {
    const text = event.target.dataset.confirm;
    if (text && !window.confirm(text)) {
        event.preventDefault();
    }
});

// Item rows on requisitions, issues and transfers.
document.querySelectorAll('[data-lines]').forEach(function (list) {
    const renumber = function () {
        list.querySelectorAll('.line-row').forEach(function (row, index) {
            row.querySelectorAll('[data-field]').forEach(function (field) {
                field.name = 'lines[' + index + '][' + field.dataset.field + ']';
            });
        });
    };
    list.parentElement.querySelector('[data-add-line]').addEventListener('click', function () {
        const row = list.querySelector('.line-row').cloneNode(true);
        row.querySelectorAll('[data-field]').forEach(function (field) {
            field.value = '';
        });
        list.appendChild(row);
        renumber();
    });
    list.addEventListener('click', function (event) {
        const button = event.target.closest('[data-remove-line]');
        if (button && list.querySelectorAll('.line-row').length > 1) {
            button.closest('.line-row').remove();
            renumber();
        }
    });
    list.addEventListener('change', function (event) {
        if (event.target.dataset.field !== 'item_id') return;
        const cost = event.target.closest('.line-row').querySelector('[data-field="unit_cost"]');
        const option = event.target.selectedOptions[0];
        if (cost && option && option.dataset.cost) {
            cost.value = option.dataset.cost;
        }
    });
});

// Refresh the unread count every 30 seconds.
setInterval(function () {
    fetch('notification_center.php?count=1')
        .then(function (response) { return response.json(); })
        .then(function (data) {
            const badge = document.getElementById('unreadBadge');
            badge.textContent = data.count;
            badge.hidden = !data.count;
        })
        .catch(function () {});
}, 30000);
