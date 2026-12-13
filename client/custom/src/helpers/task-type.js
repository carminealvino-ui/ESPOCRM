define('custom:helpers/task-type', [], function () {
    const symbols = {
        'Telefonata': '☎', 'Email': '✉', 'Pagamento': '€', 'WhatsApp': '💬',
        'Archiviazione': '🗂', 'Preparazione Documento': '▤',
        'Sollecito': '❗', 'Verifica installazione': '🔧',
        'Appuntamento': '📅', 'Altro': '☑',
    };
    return {
        label: function (type) { return type || 'Da definire'; },
        symbol: function (type) { return symbols[type] || '☐'; },
        title: function (title, type) {
            const completed = /^✓\s/.test(title || '');
            return (completed ? '✓ ' : '') + (symbols[type] || '☐') + ' ' + String(title || '').replace(/^✓\s+/, '');
        },
    };
});
