(() => {
  const abrir = document.getElementById('ia-voz-abrir');
  const painel = document.getElementById('ia-voz-painel');
  const fechar = document.getElementById('ia-voz-fechar');
  const msgs = document.getElementById('ia-voz-msgs');
  const escolha = document.getElementById('ia-voz-escolha');
  const formNumero = document.getElementById('ia-voz-numero');
  const rodape = document.getElementById('ia-voz-rodape');
  const btnColar = document.getElementById('ia-voz-colar');
  const caixaCola = document.getElementById('ia-voz-cola');
  const campoCola = document.getElementById('ia-voz-cola-txt');
  const okCola = document.getElementById('ia-voz-cola-ok');
  const mic = document.getElementById('ia-voz-mic');
  const micTxt = document.getElementById('ia-voz-mic-txt');
  const aviso = document.getElementById('ia-voz-aviso');
  const btnCriar = document.getElementById('ia-voz-criar');
  const btnEditar = document.getElementById('ia-voz-editar');
  const campoEl = document.getElementById('ia-voz-campo');
  const trava = document.getElementById('ia-voz-trava');
  const travaTxt = document.getElementById('ia-voz-trava-txt');
  const btnRelatorio = document.getElementById('ia-voz-relatorio');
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
  const filtrosRelatorio = [
    { chave: 'de', pergunta: 'Diga o período inteiro. Exemplo: do dia 6 de agosto de 2026 até o dia 10 de agosto de 2026.' },
    { chave: 'ate', pergunta: 'Data final do relatório' },
    { chave: 'estado', pergunta: 'Situação: ativas, todas, pendente, reserva, andamento, concluída, no-show ou cancelada' },
    { chave: 'motorista', pergunta: 'Motorista. Diga o nome ou todos' },
    { chave: 'q', pergunta: 'Cliente ou número. Diga todos se não quiser filtrar' },
  ];
  let passo = 0;
  let campoCriar = 'cliente';
  let perguntaCriar = 'Pode falar a reserva inteira de uma vez, ou só o nome completo.';
  let campoRel = 'de';
  let tipoViagem = 'ida';
  if (!abrir || !painel || !mic || !msgs || !escolha || !rodape) return;

  const csrf = document.querySelector('meta[name="csrf"]')?.getAttribute('content') || '';
  let modo = '';
  let reservaId = 0;
  let gravando = false;
  let enviando = false;
  let descartar = false;
  let geracao = 0;
  let envioCtrl = null;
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
    const andar = () => {
      if (id !== digitando) return;
      i += 1;
      p.textContent = texto.slice(0, i);
      msgs.scrollTop = msgs.scrollHeight;
      if (i < texto.length) window.setTimeout(andar, 14);
    };
    andar();
  };

  const bolhaAcoes = (itens) => {
    if (!itens.length) return;
    const caixa = document.createElement('div');
    caixa.className = 'ia-voz-acoes';
    itens.forEach((item) => {
      const a = document.createElement('a');
      a.className = 'ia-voz-acao' + (item.pdf ? ' ia-voz-acao-pdf' : '');
      a.href = item.url;
      a.textContent = item.texto;
      caixa.appendChild(a);
    });
    msgs.appendChild(caixa);
    msgs.scrollTop = msgs.scrollHeight;
  };

  const travar = (texto) => {
    if (!trava) return;
    if (travaTxt && texto) travaTxt.textContent = texto;
    trava.hidden = false;
  };

  const soltar = () => {
    if (trava) trava.hidden = true;
  };

  const pintarCampo = (id, campo, valor) => {
    const dlg = document.getElementById('dlg-ver-' + id);
    if (!dlg) return;
    const campoNome = dlg.querySelector('[name="' + campo + '"]');
    if (campoNome && 'value' in campoNome) campoNome.value = valor;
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
    campoCriar = 'cliente';
    perguntaCriar = 'Pode falar a reserva inteira de uma vez, ou só o nome completo.';
    campoRel = 'de';
    tipoViagem = 'ida';
    soltar();
    escolha.hidden = false;
    if (formNumero) formNumero.hidden = true;
    rodape.hidden = true;
    if (btnColar) btnColar.hidden = true;
    if (caixaCola) caixaCola.hidden = true;
    if (campoCola) campoCola.value = '';
    if (micTxt) micTxt.textContent = 'Gravar';
  };

  const mostrarColar = (ligado) => {
    if (btnColar) btnColar.hidden = !ligado;
    if (!ligado && caixaCola) caixaCola.hidden = true;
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

  const listaAtual = () => (modo === 'relatorio' ? filtrosRelatorio : filtroAtual());

  const abrirCampo = () => {
    if (modo === 'relatorio') {
      const item = filtrosRelatorio[passo];
      if (!item) return;
      if (formNumero) formNumero.hidden = true;
      escolha.hidden = true;
      rodape.hidden = false;
      if (campoEl) campoEl.textContent = item.pergunta;
      bolha(item.pergunta);
      mostrarColar(false);
      if (!micRecusado) comecar();
      return;
    }
    if (formNumero) formNumero.hidden = true;
    escolha.hidden = true;
    rodape.hidden = false;
    if (campoEl) campoEl.textContent = perguntaCriar;
    bolha(perguntaCriar);
    travar('A IA está montando a reserva. O painel fica parado até ela terminar.');
    mostrarColar(true);
    if (!micRecusado) comecar();
  };

  const setAberto = (aberto) => {
    painel.hidden = !aberto;
    abrir.hidden = aberto;
    abrir.setAttribute('aria-expanded', aberto ? 'true' : 'false');
    if (!aberto) {
      soltar();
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

  const prepararCorpo = () => {
    const corpo = new FormData();
    corpo.append('csrf', csrf);
    corpo.append('modo', modo === 'editar' ? 'editar' : (modo === 'relatorio' ? 'relatorio' : 'criar'));
    corpo.append('id', modo === 'editar' ? String(reservaId) : '');
    if (modo === 'criar') {
      corpo.append('campo', campoCriar);
      if (campoCriar === 'cliente') corpo.append('reiniciar', '1');
    } else if (modo === 'relatorio') {
      corpo.append('campo', campoRel);
      if (campoRel === 'de') corpo.append('reiniciar', '1');
    }
    return corpo;
  };

  const tratar = (dados) => {
    if (modo === 'criar' && dados.aceito && dados.continua && dados.pergunta) {
      campoCriar = dados.campo || campoCriar;
      perguntaCriar = dados.pergunta;
      enviando = false;
      mic.disabled = false;
      if (okCola) okCola.disabled = false;
      abrirCampo();
      return;
    }
    if (modo === 'relatorio' && dados.aceito && dados.continua) {
      if (dados.campo) campoRel = dados.campo;
      enviando = false;
      mic.disabled = false;
      if (dados.pergunta) {
        if (campoEl) campoEl.textContent = dados.pergunta;
        bolha(dados.pergunta);
        rodape.hidden = false;
        mostrarColar(false);
        if (!micRecusado) comecar();
        return;
      }
      passo += 1;
      abrirCampo();
      return;
    }
    if ((modo === 'criar' || modo === 'relatorio' || modo === 'editar') && dados.continua && !dados.aceito) {
      bolha(dados.resposta || 'Grave este campo de novo.');
      rodape.hidden = false;
      mostrarColar(modo === 'criar');
      enviando = false;
      mic.disabled = false;
      if (okCola) okCola.disabled = false;
      if (micTxt) micTxt.textContent = 'Gravar';
      if (aviso) aviso.textContent = 'Toque em Gravar e fale de novo.';
      return;
    }
    if (modo === 'editar' && dados.aceito && dados.continua) {
      if (dados.campo) pintarCampo(reservaId, dados.campo, dados.valor || '');
      bolha(dados.resposta || 'Alteração feita.');
      rodape.hidden = false;
      if (campoEl) campoEl.textContent = 'Quer alterar mais alguma coisa? Diga o campo ou diga pronto.';
      enviando = false;
      mic.disabled = false;
      return;
    }
    bolha(dados.resposta || dados.erro || 'Não consegui concluir agora.');
    const acoes = [];
    if (dados.url_pdf) acoes.push({ url: dados.url_pdf, texto: 'Gerar PDF', pdf: true });
    if (dados.url) acoes.push({ url: dados.url, texto: 'Ver relatório', pdf: false });
    if (acoes.length) bolhaAcoes(acoes);
    else if (dados.url) bolhaAcoes([{ url: dados.url, texto: 'Ver relatório' }]);
    if (dados.continua) {
      rodape.hidden = false;
      mostrarColar(modo === 'criar');
    } else {
      window.setTimeout(mostrarEscolha, 400);
    }
  };

  const enviar = async (blob) => {
    enviando = true;
    mic.disabled = true;
    if (okCola) okCola.disabled = true;
    rodape.hidden = true;
    const caixa = obra();
    const corpo = prepararCorpo();
    if (modo === 'criar') travar('A IA está montando a reserva. O painel fica parado até ela terminar.');
    if (modo === 'editar') travar('A IA está editando a reserva #' + reservaId + '. O restante não muda.');
    corpo.append('audio', blob, 'pedido.webm');
    const ctrl = new AbortController();
    envioCtrl = ctrl;
    const g = geracao;
    try {
      const resp = await fetch('index.php?p=ia-voz', { method: 'POST', body: corpo, credentials: 'same-origin', signal: ctrl.signal });
      const dados = await resp.json();
      if (g !== geracao) return;
      caixa.remove();
      tratar(dados);
    } catch (e) {
      if (g !== geracao) return;
      caixa.remove();
      bolha('Não consegui enviar o áudio. Grave de novo.');
      rodape.hidden = false;
    } finally {
      if (g !== geracao) return;
      enviando = false;
      mic.disabled = false;
      if (okCola) okCola.disabled = false;
      if (!gravando) {
        if (micTxt) micTxt.textContent = 'Gravar';
        if (aviso) aviso.textContent = 'O áudio segue direto. A transcrição não aparece no chat.';
      }
    }
  };

  const reiniciarConversa = () => {
    geracao += 1;
    descartar = true;
    if (envioCtrl) {
      envioCtrl.abort();
      envioCtrl = null;
    }
    enviando = false;
    mic.disabled = false;
    mic.classList.remove('is-on');
    mic.setAttribute('aria-pressed', 'false');
    if (timer) {
      clearInterval(timer);
      timer = null;
    }
    if (gravando && recorder && recorder.state !== 'inactive') {
      gravando = false;
      recorder.stop();
    } else {
      gravando = false;
      descartar = false;
      pedacos = [];
      recorder = null;
      pararFaixa();
    }
    msgs.replaceChildren();
    mostrarEscolha();
    bolha('Conversa reiniciada. Escolha de novo e grave outra vez.');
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
      if (descartar) {
        descartar = false;
        if (micTxt) micTxt.textContent = 'Gravar';
        return;
      }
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
    const g = geracao;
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
    if (g !== geracao) {
      stream.getTracks().forEach((trilha) => trilha.stop());
      stream = null;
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

  const pararGravacao = () => {
    if (!gravando) return;
    descartar = true;
    pararEEnviar();
  };

  btnColar?.addEventListener('click', () => {
    if (enviando || modo !== 'criar') return;
    pararGravacao();
    if (!caixaCola) return;
    caixaCola.hidden = !caixaCola.hidden;
    if (!caixaCola.hidden) campoCola?.focus();
  });

  okCola?.addEventListener('click', async () => {
    if (enviando || modo !== 'criar') return;
    const texto = (campoCola?.value || '').trim();
    if (texto.length < 20) {
      bolha('Cole o texto completo da reserva.');
      return;
    }
    pararGravacao();
    enviando = true;
    mic.disabled = true;
    okCola.disabled = true;
    const caixa = obra();
    const corpo = prepararCorpo();
    corpo.append('texto', texto);
    travar('A IA está montando a reserva. O painel fica parado até ela terminar.');
    const ctrl = new AbortController();
    envioCtrl = ctrl;
    const g = geracao;
    try {
      const resp = await fetch('index.php?p=ia-voz', { method: 'POST', body: corpo, credentials: 'same-origin', signal: ctrl.signal });
      const dados = await resp.json();
      if (g !== geracao) return;
      caixa.remove();
      if (campoCola) campoCola.value = '';
      if (caixaCola) caixaCola.hidden = true;
      tratar(dados);
    } catch (e) {
      if (g !== geracao) return;
      caixa.remove();
      bolha('Não consegui enviar o texto. Cole de novo.');
      rodape.hidden = false;
      mostrarColar(true);
    } finally {
      if (g !== geracao) return;
      enviando = false;
      mic.disabled = false;
      okCola.disabled = false;
    }
  });

  mic.addEventListener('click', () => {
    if (enviando) return;
    if (gravando) {
      pararEEnviar();
      return;
    }
    micRecusado = false;
    comecar();
  });

  document.getElementById('ia-voz-cancelar')?.addEventListener('click', () => {
    reiniciarConversa();
  });

  btnCriar?.addEventListener('click', () => {
    modo = 'criar';
    reservaId = 0;
    passo = 0;
    campoCriar = 'cliente';
    perguntaCriar = 'Pode falar a reserva inteira de uma vez, ou só o nome completo.';
    campoRel = 'de';
    tipoViagem = 'ida';
    if (formNumero) formNumero.hidden = true;
    travar('A IA está montando a reserva. O painel fica parado até ela terminar.');
    abrirCampo();
  });

  btnEditar?.addEventListener('click', () => {
    modo = 'editar';
    escolha.hidden = true;
    rodape.hidden = true;
    formNumero.hidden = false;
    formNumero.querySelector('input')?.focus();
  });

  btnRelatorio?.addEventListener('click', () => {
    modo = 'relatorio';
    reservaId = 0;
    passo = 0;
    campoRel = 'de';
    if (formNumero) formNumero.hidden = true;
    abrirCampo();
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
    travar('A IA está na reserva #' + id + '. Ela só muda o que você pedir e não exclui.');
    window.setTimeout(() => {
      caixa.remove();
      bolha('O QUE VC QUER ALTERAR?');
      if (campoEl) campoEl.textContent = 'Diga o campo e o novo valor.';
      rodape.hidden = false;
    }, 900);
  });
})();
