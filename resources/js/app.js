// Older versions kept the enrollment secret in this browser for 14 days, which let the device stand in
// for the eyes. Remove what is left of it.
window.indexedDB?.deleteDatabase('igracias-periocular');
