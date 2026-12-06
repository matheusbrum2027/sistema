(() => {
  const abrir = document.getElementById('ia-voz-abrir');
  const painel = document.getElementById('ia-voz-painel');
  const fechar = document.getElementById('ia-voz-fechar');
  const msgs = document.getElementById('ia-voz-msgs');
  const escolha = document.getElementById('ia-voz-escolha');
  const formNumero = document.getElementById('ia-voz-numero');
  const rodape = document.getElementById('ia-voz-rodape');
  const mic = document.getElementById('ia-voz-mic');
  const micTxt = document.getElementById('ia-voz-mic-txt');
  const aviso = document.getElementById('ia-voz-aviso');
  const btnCriar = document.getElementById('ia-voz-criar');
  const btnEditar = document.getElementById('ia-voz-editar');
  const campoEl = document.getElementById('ia-voz-campo');
  const filtros = [
    { chave: 'cliente', pergunta: 'Nome completo' },
    { chave: 'documento', pergunta: 'CPF/CNPJ' },
    { chave: 'email', pergunta: 'Email' },
    { chave: 'telefone', pergunta: 'Telefone' },
    { chave: 'tipo', pergunta: 'Tipo de viagem: somente ida, ida e volta, volta ou por hora' },
    { chave: 'origem', pergunta: 'Local de embarque' },
    { chave: 'destino', pergunta: 'Local de desembarque' },
    { chave: 'data', pergunta: 'Data do embarque' },
    { chave: 'status', pergunta: 'Status inicial: pendente, reserva, andamento, concluída ou no-show' },
  ];
  let passo = 0;
  let tipoViagem = 'ida';
  if (!abrir || !painel || !mic || !msgs || !escolha || !rodape) return;

  const csrf = document.querySelector('meta[name="csrf"]')?.getAttribute('content') || '';
  let modo = '';
  let reservaId = 0;
  let gravando = false;
  let enviando = false;
  let recorder = null;
  let stream = null;
  let pedacos = [];
  let timer = null;
  let inicio = 0;
  let digitando = 0;
  let micRecusado = false;

  const bolha = (texto) => {
    const p = document.createElement('p');
    p.className = 'ia-voz-bolha ia-voz-ia';
    p.textContent = '';
    msgs.appendChild(p);
    msgs.scrollTop = msgs.scrollHeight;
    const id = ++digitando;
    let i = 0;
    const passo = () => {
      if (id !== digitando) return;
      i += 1;
      p.textContent = texto.slice(0, i);
      msgs.scrollTop = msgs.scrollHeight;
      if (i < texto.length) window.setTimeout(passo, 14);
    };
    passo();
  };

  const obra = () => {
    const caixa = document.createElement('div');
    caixa.className = 'ia-voz-obra';
    caixa.setAttribute('aria-label', 'Processando');
    caixa.innerHTML = '<i></i><i></i><i></i>';
    msgs.appendChild(caixa);
    msgs.scrollTop = msgs.scrollHeight;
    return caixa;
  };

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

  const mostrarEscolha = () => {
    modo = '';
    reservaId = 0;
    passo = 0;
    tipoViagem = 'ida';
    escolha.hidden = false;
    if (formNumero) formNumero.hidden = true;
    rodape.hidden = true;
    if (micTxt) micTxt.textContent = 'Gravar';
  };

  const filtroAtual = () => {
    const lista = filtros.filter((item) => !(tipoViagem === 'hora' && item.chave === 'destino'));
    if (tipoViagem === 'hora') {
      return lista.map((item) => {
        if (item.chave === 'origem') return { ...item, pergunta: 'Endereço de início' };
        if (item.chave === 'data') return { ...item, pergunta: 'Data' };
        return item;
      });
    }
    return lista;
  };

  const abrirCampo = () => {
    const item = filtroAtual()[passo];
    if (!item) return;
    if (formNumero) formNumero.hidden = true;
    escolha.hidden = true;
    rodape.hidden = false;
    if (campoEl) campoEl.textContent = item.pergunta;
    bolha(item.pergunta);
    if (!micRecusado) comecar();
  };

  const setAberto = (aberto) => {
    painel.hidden = !aberto;
    abrir.hidden = aberto;
    abrir.setAttribute('aria-expanded', aberto ? 'true' : 'false');
    if (!aberto) {
      if (gravando && recorder && recorder.state !== 'inactive') recorder.stop();
      gravando = false;
      pararFaixa();
      return;
    }
    msgs.replaceChildren();
    mostrarEscolha();
  };

  abrir.addEventListener('click', () => setAberto(painel.hidden));
  fechar?.addEventListener('click', () => setAberto(false));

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
    rodape.hidden = true;
    const caixa = obra();
    const corpo = new FormData();
    corpo.append('csrf', csrf);
    corpo.append('modo', modo === 'editar' ? 'editar' : 'criar');
    corpo.append('id', modo === 'editar' ? String(reservaId) : '');
    if (modo === 'criar') {
      const item = filtroAtual()[passo];
      corpo.append('campo', item ? item.chave : '');
      if (item && item.chave === 'cliente') corpo.append('reiniciar', '1');
    }
    corpo.append('audio', blob, 'pedido.webm');
    try {
      const resp = await fetch('index.php?p=ia-voz', { method: 'POST', body: corpo, credentials: 'same-origin' });
      const dados = await resp.json();
      caixa.remove();
      if (modo === 'criar' && dados.aceito && dados.continua) {
        if (dados.tipo) tipoViagem = dados.tipo;
        passo += 1;
        enviando = false;
        mic.disabled = false;
        abrirCampo();
        return;
      }
      if (modo === 'criar' && dados.continua && !dados.aceito) {
        bolha(dados.resposta || 'Grave este campo de novo.');
        rodape.hidden = false;
        enviando = false;
        mic.disabled = false;
        comecar();
        return;
      }
      bolha(dados.resposta || dados.erro || 'Não consegui concluir agora.');
      if (dados.continua) {
        rodape.hidden = false;
      } else {
        window.setTimeout(mostrarEscolha, 400);
      }
    } catch (e) {
      caixa.remove();
      bolha('Não consegui enviar o áudio. Grave de novo.');
      rodape.hidden = false;
    } finally {
      enviando = false;
      mic.disabled = false;
      if (micTxt) micTxt.textContent = 'Gravar';
      if (aviso) aviso.textContent = 'O áudio segue direto. A transcrição não aparece no chat.';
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
        bolha('A gravação ficou curta demais. Fale de novo.');
        if (micTxt) micTxt.textContent = 'Gravar';
        return;
      }
      enviar(blob);
    };
    if (atual.state !== 'inactive') atual.stop();
    else atual.onstop();
  };

  const comecar = async () => {
    if (enviando || gravando || micRecusado) return;
    if (!navigator.mediaDevices || typeof MediaRecorder === 'undefined') {
      micRecusado = true;
      if (aviso) aviso.textContent = 'Este navegador não libera o microfone.';
      return;
    }
    try {
      stream = await navigator.mediaDevices.getUserMedia({ audio: true });
    } catch (e) {
      micRecusado = true;
      if (aviso) aviso.textContent = 'Permita o microfone deste site e toque em Gravar.';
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
    if (aviso) aviso.textContent = 'Gravando. Toque em Enviar quando terminar.';
    timer = setInterval(tempo, 250);
  };

  mic.addEventListener('click', () => {
    if (enviando) return;
    if (gravando) {
      pararEEnviar();
      return;
    }
    micRecusado = false;
    comecar();
  });

  btnCriar?.addEventListener('click', () => {
    modo = 'criar';
    reservaId = 0;
    passo = 0;
    tipoViagem = 'ida';
    if (formNumero) formNumero.hidden = true;
    abrirCampo();
  });

  btnEditar?.addEventListener('click', () => {
    modo = 'editar';
    escolha.hidden = true;
    rodape.hidden = true;
    formNumero.hidden = false;
    formNumero.querySelector('input')?.focus();
  });

  formNumero?.addEventListener('submit', (ev) => {
    ev.preventDefault();
    const bruto = formNumero.querySelector('input')?.value || '';
    const id = Number.parseInt(bruto, 10);
    if (!Number.isFinite(id) || id <= 0) {
      bolha('Informe só o número da reserva.');
      return;
    }
    reservaId = id;
    formNumero.hidden = true;
    const caixa = obra();
    window.setTimeout(() => {
      caixa.remove();
      bolha('O QUE VC QUER ALTERAR?');
      rodape.hidden = false;
    }, 900);
  });
})();
