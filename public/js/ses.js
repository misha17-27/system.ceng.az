// The microphone next to the search field. What was said goes into the field and is looked for at once. The field keeps it on the page that opens:
// if it was heard wrong, it is corrected there.
// First the browser is asked to understand Azerbaijani itself. If it cannot, the recording goes to our own server,
// and where that is not set up either, the page says which browser can do it.
// Brave has the means to ask and nobody who answers: it is not asked at all, or the first words would be lost in the meantime.
(() => {
  const form = document.querySelector('.find');
  const mic = form.querySelector('.mic');
  const field = form.elements.q;
  const note = form.querySelector('[role=status]');
  const LIMIT = 10;
  const PAUSE = 1.5;
  const RATE = 16000;
  const Ear = window.SpeechRecognition || window.webkitSpeechRecognition;
  // Browsers give the microphone only to HTTPS and to this computer itself.
  const records = Boolean(form.dataset.voice && navigator.mediaDevices?.getUserMedia && window.MediaRecorder && window.OfflineAudioContext);
  // No browser of an iPhone understands Azerbaijani, and another one would not help.
  const isApple = /iPhone|iPad|iPod/.test(navigator.userAgent) || (navigator.platform === 'MacIntel' && navigator.maxTouchPoints > 1);
  const CANNOT = isApple ? 'Bu telefon danışığı yazıya çevirə bilmir. Mətnlə axtarın.' : 'Bu brauzer danışığı yazıya çevirə bilmir. Saytı Chrome və ya Edge ilə açın, ya da mətnlə axtarın.';
  const REFUSED = `Mikrofona icazə verilməyib. ${isApple ? 'Mətnlə axtarın.' : 'Ünvanın solundakı işarəni basıb icazə verin. Belə işarə yoxdursa, saytı Chrome və ya Edge ilə açın.'}`;
  const MISSING = 'Mikrofon tapılmadı. Mətnlə axtarın.';
  const BUSY = 'Mikrofonu başqa proqram işlədir. Onu bağlayın və düyməni yenidən basın.';
  const SILENCE = 'Səs eşidilmədi. Düyməni basın və yenidən deyin.';
  const STALE = 'Bu səhifə köhnəlib. Onu yeniləyin və yenidən deyin.';
  let understands = Boolean(Ear && window.isSecureContext && !navigator.brave);
  let stop = null;

  const say = (text) => { note.textContent = text; };
  const name = (text) => { mic.title = text; mic.setAttribute('aria-label', text); };
  const listening = (how) => {
    stop = how;
    mic.classList.toggle('on', Boolean(how));
    name(how ? 'Dayandır' : 'Səslə axtar');
  };
  const type = (why) => {
    const cannot = !understands && !records;
    if (cannot) { name('Mətnlə axtarın'); }
    say(why || (cannot ? CANNOT : 'Mətnlə axtarın.'));
    field.focus();
  };
  const heard = (text) => {
    field.value = text.replace(/[.,!?…\s]+$/u, '');
    say('Axtarılır…');
    form.submit();
  };

  const listen = () => {
    const ear = new Ear();
    let result = '';
    let problem = '';
    ear.lang = 'az-AZ';
    const timer = setTimeout(() => ear.stop(), LIMIT * 1000);
    ear.onresult = (event) => { result = event.results[0][0].transcript.trim(); };
    ear.onerror = (event) => { problem = event.error; };
    ear.onend = () => {
      clearTimeout(timer);
      listening(null);
      if (result) { heard(result); return; }
      if (problem === 'not-allowed') { type(REFUSED); return; }
      if (problem === 'audio-capture') { type(MISSING); return; }
      // A browser with nobody who understands says “network”. So does Chrome without the internet, which can do it again later.
      if (['language-not-supported', 'service-not-allowed', 'network'].includes(problem)) {
        const isOffline = problem === 'network' && !navigator.onLine;
        understands = isOffline && !records;
        if (records) { record(); } else { type(isOffline ? 'Səslə axtarış üçün internet lazımdır. Mətnlə axtarın.' : ''); }
        return;
      }
      say(SILENCE);
    };
    ear.start();
    listening(() => ear.stop());
    say('Danışın…');
  };

  // Whoever has said something and then is silent for a while has finished. Where it is too loud to tell, the button and the ten seconds remain.
  const onceSilent = (stream, finish) => {
    const sound = new AudioContext();
    const meter = sound.createAnalyser();
    const wave = new Float32Array(meter.fftSize);
    sound.createMediaStreamSource(stream).connect(meter);
    let quietest = 0.02;
    let spoken = 0;
    let last = 0;
    const timer = setInterval(() => {
      meter.getFloatTimeDomainData(wave);
      const level = Math.sqrt(wave.reduce((sum, sample) => sum + sample * sample, 0) / wave.length);
      if (level) { quietest = Math.min(quietest, level); }
      if (level > Math.max(0.01, quietest * 3)) { spoken += 1; last = performance.now(); }
      // The press of the button itself is heard as well, but it is short.
      if (spoken > 3 && performance.now() - last > PAUSE * 1000) { finish(); }
    }, 100);
    return () => { clearInterval(timer); sound.close(); };
  };

  // One channel, 16 000 samples a second, 16 bits: speech programs read it without converting. Nothing if the microphone has heard nothing at all.
  const wav = async (blob) => {
    const sound = await new OfflineAudioContext(1, 1, RATE).decodeAudioData(await blob.arrayBuffer());
    const samples = sound.getChannelData(0).subarray(0, LIMIT * RATE);
    if (!samples.some((sample) => Math.abs(sample) > 0.003)) { return null; }
    const view = new DataView(new ArrayBuffer(44 + samples.length * 2));
    const text = (at, letters) => { [...letters].forEach((letter, i) => view.setUint8(at + i, letter.charCodeAt(0))); };
    text(0, 'RIFF'); view.setUint32(4, 36 + samples.length * 2, true); text(8, 'WAVEfmt ');
    view.setUint32(16, 16, true); view.setUint16(20, 1, true); view.setUint16(22, 1, true); view.setUint32(24, RATE, true);
    view.setUint32(28, RATE * 2, true); view.setUint16(32, 2, true); view.setUint16(34, 16, true);
    text(36, 'data'); view.setUint32(40, samples.length * 2, true);
    samples.forEach((sample, i) => view.setInt16(44 + i * 2, Math.max(-1, Math.min(1, sample)) * 32767, true));
    return new Blob([view], { type: 'audio/wav' });
  };

  const send = async (sound) => {
    const body = new FormData();
    body.append('sound', sound, 'ses.wav');
    const answer = await fetch(form.dataset.voice, { method: 'POST', body, headers: { 'X-CSRF-TOKEN': form.dataset.token, Accept: 'application/json' } });
    // Signed out in the meantime, or the page was open for too long.
    if ([401, 419].includes(answer.status)) { say(STALE); return; }
    const told = await answer.json();
    if (answer.ok) { heard(told.text); } else { type(answer.status === 422 ? `${told.message} Mətnlə axtarın.` : ''); }
  };

  const record = async () => {
    let stream;
    // While the browser asks for the microphone, another press changes nothing.
    stop = () => {};
    try {
      stream = await navigator.mediaDevices.getUserMedia({ audio: true });
    } catch (refusal) {
      stop = null;
      type({ NotAllowedError: REFUSED, NotReadableError: BUSY }[refusal.name] || MISSING);
      return;
    }
    const recorder = new MediaRecorder(stream);
    const parts = [];
    const finish = () => { if (recorder.state === 'recording') { recorder.stop(); } };
    const timer = setTimeout(finish, LIMIT * 1000);
    const forget = onceSilent(stream, finish);
    recorder.ondataavailable = (event) => { parts.push(event.data); };
    recorder.onstop = async () => {
      clearTimeout(timer);
      forget();
      stream.getTracks().forEach((track) => track.stop());
      listening(null);
      mic.disabled = true;
      say('Səs yazıya çevrilir. Bir neçə saniyə gözləyin…');
      try {
        const sound = await wav(new Blob(parts));
        if (sound) { await send(sound); } else { say(SILENCE); }
      } catch { type(); }
      mic.disabled = false;
    };
    recorder.start();
    listening(finish);
    say('Danışın. Bitirəndə bir az gözləyin və ya düyməni yenidən basın.');
  };

  mic.addEventListener('click', (event) => {
    // The second press of a double click.
    if (event.detail > 1) { return; }
    if (stop) { stop(); } else if (understands) { listen(); } else if (records) { record(); } else { type(); }
  });
  // Back from what was found, the page is as it was left.
  window.addEventListener('pageshow', (event) => { if (event.persisted) { say(''); } });
  if (!understands && !records) { name('Mətnlə axtarın'); }
  mic.hidden = false;
})();
