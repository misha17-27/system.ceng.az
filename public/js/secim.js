/*
 * A field that opens and holds many ticks, see partials/choose.blade.php. The ticks work without this script:
 * it keeps what the closed field says up to date while they are changed, and looks through a long list.
 */
(() => {
    // The same as Text::fold() on the server: "MƏKTƏB", "mekteb" and "Məktəb" are one word.
    const LETTERS = { ə: 'e', ı: 'i', ö: 'o', ü: 'u', ğ: 'g', ş: 's', ç: 'c' };
    const fold = (text) => text.replace(/İ/g, 'i').replace(/I/g, 'ı').toLowerCase().replace(/[əıöüğşç]/g, (letter) => LETTERS[letter]);

    document.querySelectorAll('.pick').forEach((pick) => {
        const said = pick.querySelector('summary span');
        const rows = [...pick.querySelectorAll('.check')].map((row) => ({ row, tick: row.querySelector('input'), text: row.textContent.trim() }));
        const tell = () => {
            const ticked = rows.filter(({ tick }) => tick.checked).map(({ text }) => text);
            said.textContent = ticked.length ? `${ticked.length} ${pick.dataset.some}: ${ticked.join('; ')}` : pick.dataset.none;
        };
        pick.addEventListener('change', tell);
        // After a step back or a reload the browser puts the ticks back by itself.
        window.addEventListener('pageshow', tell);

        const find = pick.querySelector('input[type=search]');
        if (! find) {
            return;
        }
        const nothing = pick.querySelector('[role=status]');
        find.hidden = false;
        find.addEventListener('input', () => {
            const words = fold(find.value).split(/\s+/);
            rows.forEach(({ row, text }) => {
                row.hidden = ! words.every((word) => fold(text).includes(word));
            });
            nothing.hidden = rows.some(({ row }) => ! row.hidden);
        });
        // Enter would save the whole form.
        find.addEventListener('keydown', (event) => event.key === 'Enter' && event.preventDefault());
    });
})();
