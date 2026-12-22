// Progressive enhancement only; every action works without JS except optional location capture.
document.getElementById('navToggle')?.addEventListener('click', () =>
  document.getElementById('mainNav')?.classList.toggle('open'));

const punchForm = document.getElementById('punchForm');
if (punchForm) {
  punchForm.addEventListener('submit', (ev) => {
    const share = document.getElementById('shareLoc');
    if (!share?.checked || !navigator.geolocation || punchForm.dataset.locDone) return;
    ev.preventDefault();
    const submitter = ev.submitter;
    const finish = () => { punchForm.dataset.locDone = '1'; punchForm.requestSubmit(submitter); };
    navigator.geolocation.getCurrentPosition(
      (pos) => {
        document.getElementById('lat').value = pos.coords.latitude.toFixed(7);
        document.getElementById('lng').value = pos.coords.longitude.toFixed(7);
        finish();
      },
      finish, // denied/unavailable: punch proceeds without location (flagged no_location if geofence on)
      { timeout: 6000, maximumAge: 60000 }
    );
  });
}
