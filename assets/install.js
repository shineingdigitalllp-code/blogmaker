(() => {
  const button = document.querySelector('#install-app');
  const help = document.querySelector('#install-help');
  const standalone = window.matchMedia('(display-mode: standalone)');
  let installOffer = null;
  let installed = false;

  function syncInstallButton() {
    button.classList.toggle('hidden', installed || standalone.matches || navigator.standalone === true);
  }

  window.addEventListener('beforeinstallprompt', event => {
    event.preventDefault();
    installOffer = event;
    syncInstallButton();
  });

  window.addEventListener('appinstalled', () => {
    installed = true;
    installOffer = null;
    if (help.open) help.close();
    syncInstallButton();
  });

  standalone.addEventListener('change', syncInstallButton);
  syncInstallButton();

  function showInstallHelp() {
    const appleMobile = /iPad|iPhone|iPod/.test(navigator.userAgent)
      || (navigator.platform === 'MacIntel' && navigator.maxTouchPoints > 1);
    document.querySelector('#install-help-copy').textContent = appleMobile
      ? 'Open this page in Safari. Tap Share, then Add to Home Screen.'
      : 'Open the browser menu and look for Install app. In Microsoft Edge, open Apps and choose Install this site as an app.';
    help.showModal();
  }

  button.addEventListener('click', async () => {
    if (!installOffer) {
      showInstallHelp();
      return;
    }
    const offer = installOffer;
    installOffer = null;
    try {
      await offer.prompt();
    } catch {
      showInstallHelp();
    }
  });
})();
