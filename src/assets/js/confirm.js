// A form with data-confirm="question" asks before it is sent (the delete buttons in the admin). This is a file instead
// of onsubmit="...", because the Content Security Policy in .htaccess blocks inline scripts.
document.addEventListener('submit', (event) => {
    const question = event.target.dataset.confirm;
    if (question && !confirm(question)) {
        event.preventDefault();
    }
});
