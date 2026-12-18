// A form with data-confirm="question" asks before it is sent (the delete buttons in the admin). A button can carry its
// own data-confirm instead, for forms with several actions (admin/items.php: "Slet permanent", "Gendan alle"). This is a
// file instead of onsubmit="...", because the Content Security Policy in .htaccess blocks inline scripts.
// Capture on window, so it runs before site.js's submit handler (loaded first): a cancelled question must not leave
// the form marked as sending.
addEventListener('submit', (event) => {
    const question = event.submitter?.dataset.confirm || event.target.dataset.confirm;
    if (question && !confirm(question)) {
        event.preventDefault();
    }
}, true);
