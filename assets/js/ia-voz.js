(() => {
  const abrir = document.getElementById('ia-voz-abrir');
  const painel = document.getElementById('ia-voz-painel');
  const fechar = document.getElementById('ia-voz-fechar');
  const msgs = document.getElementById('ia-voz-msgs');
  const mic = document.getElementById('ia-voz-mic');
  const micTxt = document.getElementById('ia-voz-mic-txt');
  const aviso = document.getElementById('ia-voz-aviso');
  if (!abrir || !painel || !mic || !msgs) return;

  const csrf = document.querySelector('meta[name="csrf"]')?.getAttribute('content') || '';
  let gravando = false;
  let enviando = false;
  let recorder = null;
  let stream = null;
  let pedacos = [];
  let timer = null;
  let inicio = 0;

  const bolha = (texto, eu) => {
    const p = document.createElement('p');
    p.className = 'ia-voz-bolha ' + (eu ? 'ia-voz-eu' : 'ia-voz-ia');
    p.textContent = texto;
    msgs.appendChild(p);
    msgs.scrollTop = msgs.scrollHeight;
  };

  const setAberto = (aberto) => {
    painel.hidden = !aberto;
    abrir.hidden = aberto;
    abrir.setAttribute('aria-expanded', aberto ? 'true' : 'false');
    if (aberto) msgs.scrollTop = msgs.scrollHeight;
  };

  abrir.addEventListener('click', () => setAberto(painel.hidden));
  fechar?.addEventListener('click', () => setAberto(false));

  const pararFaixa = () => {
    if (timer) {
      clearInterval(timer);
      timer = null;
    }
    if (stream) {
      stream.getTracks().forEach((trilha) => trilha.stop());
      stream = null;
    }
  };

  const tempo = () => {
    const s = Math.min(60, Math.floor((Date.now() - inicio) / 1000));
    const mm = String(Math.floor(s / 60));
    const ss = String(s % 60).padStart(2, '0');
    if (micTxt) micTxt.textContent = 'Enviar ' + mm + ':' + ss;
    if (s >= 60) pararEEnviar();
  };

  const enviar = async (blob) => {
    enviando = true;
    mic.disabled = true;
    if (micTxt) micTxt.textContent = 'Ouvindo…';
    if (aviso) aviso.textContent = 'Ouvindo o áudio. Não digite nada: este chat não tem texto.';
    const corpo = new FormData();
    corpo.append('csrf', csrf);
    corpo.append('audio', blob, 'pedido.webm');
    try {
      const resp = await fetch('index.php?p=ia-voz', { method: 'POST', body: corpo, credentials: 'same-origin' });
      const dados = await resp.json();
      if (dados.texto) bolha(dados.texto, true);
      bolha(dados.resposta || dados.erro || 'Não consegui responder agora.', false);
    } catch (e) {
      bolha('Não consegui enviar o áudio. Tente gravar de novo.', false);
    } finally {
      enviando = false;
      mic.disabled = false;
      if (micTxt) micTxt.textContent = 'Gravar';
      if (aviso) aviso.textContent = 'Toque para gravar. Toque de novo para enviar. Não há campo para digitar.';
    }
  };

  const pararEEnviar = () => {
    if (!gravando || !recorder) return;
    gravando = false;
    mic.classList.remove('is-on');
    mic.setAttribute('aria-pressed', 'false');
    if (timer) {
      clearInterval(timer);
      timer = null;
    }
    const atual = recorder;
    const tipo = atual.mimeType || 'audio/webm';
    atual.onstop = () => {
      const blob = new Blob(pedacos, { type: tipo });
      pedacos = [];
      recorder = null;
      pararFaixa();
      if (blob.size < 800) {
        bolha('A gravação ficou curta demais. Fale o pedido e toque de novo para enviar.', false);
        if (micTxt) micTxt.textContent = 'Gravar';
        return;
      }
      enviar(blob);
    };
    if (atual.state !== 'inactive') atual.stop();
    else atual.onstop();
  };

  mic.addEventListener('click', async () => {
    if (enviando) return;
    if (gravando) {
      pararEEnviar();
      return;
    }
    if (!navigator.mediaDevices || typeof MediaRecorder === 'undefined') {
      if (aviso) aviso.textContent = 'Este navegador não libera o microfone.';
      return;
    }
    try {
      stream = await navigator.mediaDevices.getUserMedia({ audio: true });
    } catch (e) {
      if (aviso) aviso.textContent = 'Permita o microfone para falar com a IA.';
      return;
    }
    const preferido = MediaRecorder.isTypeSupported('audio/webm;codecs=opus')
      ? 'audio/webm;codecs=opus'
      : (MediaRecorder.isTypeSupported('audio/webm') ? 'audio/webm' : '');
    pedacos = [];
    recorder = preferido ? new MediaRecorder(stream, { mimeType: preferido }) : new MediaRecorder(stream);
    recorder.ondataavailable = (ev) => {
      if (ev.data && ev.data.size > 0) pedacos.push(ev.data);
    };
    recorder.start();
    gravando = true;
    inicio = Date.now();
    mic.classList.add('is-on');
    mic.setAttribute('aria-pressed', 'true');
    if (micTxt) micTxt.textContent = 'Enviar 0:00';
    if (aviso) aviso.textContent = 'Gravando. Toque em Enviar quando terminar. Máximo de 1 minuto.';
    timer = setInterval(tempo, 250);
  });
})();
