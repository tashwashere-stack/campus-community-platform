// Ask before submitting a form marked with data-confirm="...".
// (Kept in a file instead of an inline onsubmit="" attribute, because the
// Content-Security-Policy header blocks inline scripts.)
document.addEventListener("submit", function (event) {
  var message = event.target.getAttribute("data-confirm");
  if (message && !window.confirm(message)) {
    event.preventDefault();
  }
});
