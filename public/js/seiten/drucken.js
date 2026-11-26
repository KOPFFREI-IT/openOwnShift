// Print views of the PDF exports: open the print dialog after loading
// (wait briefly so that the styles are applied)
window.addEventListener('load', () => {
    setTimeout(() => window.print(), 500);
});
