/**
 * Lojas Virtuais > TikTok Shop > Publicar produtos: fotos adicionais e vídeo escolhidos no computador.
 *
 * Envia o arquivo em blocos de 1 MB (corpo binário puro) para um arquivo TEMPORÁRIO no servidor;
 * o original no computador não é alterado. Sem biblioteca e sem polling: só roda ao escolher arquivos.
 */
(function () {
    'use strict';

    var BLOCO = 1024 * 1024;
    var LIMITES = {
        foto: { max: 10 * 1024 * 1024, rotulo: '10 MB', ext: ['jpg', 'jpeg', 'png', 'webp', 'bmp'] },
        video: { max: 100 * 1024 * 1024, rotulo: '100 MB', ext: ['mp4', 'mov', 'mkv', 'wmv', 'webm', 'avi', '3gp', 'flv', 'mpeg'] },
    };
    var URL_ENVIO = '/admin/erp/tiktok/midia';

    function xsrf() {
        var m = document.cookie.match(/(?:^|; )XSRF-TOKEN=([^;]*)/);

        return m ? decodeURIComponent(m[1]) : '';
    }

    function idEnvio() {
        var a = new Uint8Array(16);

        if (window.crypto && window.crypto.getRandomValues) {
            window.crypto.getRandomValues(a);
        } else {
            for (var i = 0; i < a.length; i++) {
                a[i] = Math.floor(Math.random() * 256);
            }
        }

        return Array.prototype.map.call(a, function (b) { return ('0' + b.toString(16)).slice(-2); }).join('');
    }

    function extensao(nome) {
        var p = String(nome).toLowerCase().split('.');

        return p.length > 1 ? p.pop() : '';
    }

    function enviarBloco(caixa, tipo, arquivo, id, offset, tentativa) {
        var fim = Math.min(offset + BLOCO, arquivo.size);

        return fetch(caixa.getAttribute('data-url') || URL_ENVIO, {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                'Content-Type': 'application/octet-stream',
                'Accept': 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
                'X-XSRF-TOKEN': xsrf(),
                'X-TT-Loja': caixa.getAttribute('data-loja') || '',
                'X-TT-Produto': caixa.getAttribute('data-produto') || '',
                'X-TT-Tipo': tipo,
                'X-TT-Upload': id,
                'X-TT-Nome': encodeURIComponent(arquivo.name),
                'X-TT-Total': String(arquivo.size),
                'X-TT-Offset': String(offset),
            },
            body: arquivo.slice(offset, fim),
        }).then(function (resp) {
            return resp.json().catch(function () { return {}; }).then(function (corpo) {
                if (!resp.ok || corpo.ok === false) {
                    throw new Error(corpo.message || ('Falha no envio (' + resp.status + ').'));
                }

                return { fim: fim, corpo: corpo };
            });
        }).catch(function (erro) {
            // Reenvia o mesmo bloco uma vez em falha de rede (o servidor confere o deslocamento).
            if (tentativa < 1 && erro instanceof TypeError) {
                return enviarBloco(caixa, tipo, arquivo, id, offset, tentativa + 1);
            }

            throw erro;
        });
    }

    /** Nome curto para a tela (nunca o nome inteiro do arquivo). */
    function curto(nome) {
        var n = String(nome || '');

        return n.length > 18 ? n.slice(0, 12) + '…' + n.slice(-5) : n;
    }

    // Resolve com a resposta do último bloco ({ concluido, arquivo }).
    function enviarArquivo(caixa, tipo, arquivo, status, rotulo) {
        var id = idEnvio();

        function proximo(offset, corpo) {
            status.textContent = rotulo + ': ' + Math.min(100, Math.floor((offset / arquivo.size) * 100)) + '%';

            if (offset >= arquivo.size) {
                return Promise.resolve(corpo);
            }

            return enviarBloco(caixa, tipo, arquivo, id, offset, 0).then(function (r) {
                return proximo(r.fim, r.corpo);
            });
        }

        return proximo(0, null);
    }

    // Capa do vídeo (miniatura): primeiro quadro desenhado no navegador (140 px, JPEG leve) e enviada ao servidor.
    function capaDoVideo(arquivo) {
        return new Promise(function (resolve) {
            var url = URL.createObjectURL(arquivo);
            var video = document.createElement('video');
            var feito = false;

            function fim(blob) {
                if (feito) {
                    return;
                }

                feito = true;
                video.removeAttribute('src');
                URL.revokeObjectURL(url);
                resolve(blob);
            }

            video.muted = true;
            video.preload = 'metadata';
            video.onloadedmetadata = function () {
                try {
                    video.currentTime = Math.min(1, (video.duration || 2) / 3);
                } catch (e) {
                    fim(null);
                }
            };
            video.onseeked = function () {
                try {
                    var lado = 140;
                    var corte = Math.min(video.videoWidth, video.videoHeight);
                    var canvas = document.createElement('canvas');

                    canvas.width = lado;
                    canvas.height = lado;
                    canvas.getContext('2d').drawImage(video, (video.videoWidth - corte) / 2, (video.videoHeight - corte) / 2, corte, corte, 0, 0, lado, lado);
                    canvas.toBlob(fim, 'image/jpeg', 0.8);
                } catch (e) {
                    fim(null);
                }
            };
            video.onerror = function () { fim(null); };
            setTimeout(function () { fim(null); }, 8000);
            video.src = url;
        });
    }

    function enviarCapa(caixa, produtoArquivo, blob) {
        var url = caixa.getAttribute('data-capa-url');

        if (!url || !blob) {
            return Promise.resolve();
        }

        return fetch(url, {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                'Content-Type': 'application/octet-stream',
                'Accept': 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
                'X-XSRF-TOKEN': xsrf(),
                'X-TT-Loja': caixa.getAttribute('data-loja') || '',
                'X-TT-Produto': caixa.getAttribute('data-produto') || '',
                'X-TT-Arquivo': produtoArquivo,
            },
            body: blob,
        }).catch(function () { /* sem capa: a tela mostra o ícone de reprodução */ });
    }

    // Visualização ampliada: o arquivo completo só é pedido ao clicar na miniatura.
    var visor = null;

    function fecharVisor() {
        if (!visor) {
            return;
        }

        var v = visor.querySelector('video');

        if (v) {
            v.pause();
            v.removeAttribute('src');
            v.load();
        }

        visor.parentNode.removeChild(visor);
        visor = null;
    }

    function abrirVisor(tipo, src) {
        fecharVisor();

        visor = document.createElement('div');
        visor.className = 'erp-tt-visor';
        visor.setAttribute('role', 'dialog');
        visor.setAttribute('aria-modal', 'true');

        var fechar = document.createElement('button');

        fechar.type = 'button';
        fechar.className = 'erp-tt-visor__fechar';
        fechar.setAttribute('aria-label', 'Fechar');
        fechar.textContent = '×';
        visor.appendChild(fechar);

        var midia;

        if (tipo === 'video') {
            midia = document.createElement('video');
            midia.controls = true;
            midia.autoplay = true;
            midia.setAttribute('playsinline', '');
            midia.onerror = function () {
                var aviso = document.createElement('p');

                aviso.className = 'erp-tt-visor__aviso';
                aviso.textContent = 'Este formato não toca no navegador, mas pode ser enviado à TikTok normalmente.';
                if (midia.parentNode) {
                    midia.parentNode.replaceChild(aviso, midia);
                }
            };
        } else {
            midia = document.createElement('img');
            midia.alt = '';
        }

        midia.className = 'erp-tt-visor__midia';
        midia.src = src;
        visor.appendChild(midia);
        visor.addEventListener('click', function (ev) {
            if (ev.target === visor || ev.target === fechar) {
                fecharVisor();
            }
        });
        document.body.appendChild(visor);
        fechar.focus();
    }

    document.addEventListener('click', function (ev) {
        var alvo = ev.target && ev.target.closest ? ev.target.closest('[data-tt-ver]') : null;

        if (alvo) {
            ev.preventDefault();
            abrirVisor(alvo.getAttribute('data-tt-ver'), alvo.getAttribute('data-src') || '');
        }
    });

    document.addEventListener('keydown', function (ev) {
        if (visor && ev.key === 'Escape') {
            ev.stopPropagation();
            fecharVisor();
        }
    }, true);

    function atualizarTela(caixa) {
        var raiz = caixa.closest('[wire\\:id]');
        var comp = raiz && window.Livewire ? window.Livewire.find(raiz.getAttribute('wire:id')) : null;

        if (comp) {
            comp.call('midiasTiktokAtualizadas');
        }
    }

    document.addEventListener('change', function (ev) {
        var input = ev.target;

        if (!input || !input.matches || !input.matches('input[data-tt-midia-input]')) {
            return;
        }

        var caixa = input.closest('[data-tt-midia]');
        var status = caixa ? caixa.querySelector('[data-tt-midia-status]') : null;
        var tipo = input.getAttribute('data-tt-midia-input');
        var lim = LIMITES[tipo];
        var arquivos = Array.prototype.slice.call(input.files || []);

        if (!caixa || !status || !lim || arquivos.length === 0) {
            return;
        }

        input.disabled = true;
        status.textContent = '';

        var fila = Promise.resolve();
        var erros = [];

        arquivos.forEach(function (arquivo) {
            fila = fila.then(function () {
                if (lim.ext.indexOf(extensao(arquivo.name)) === -1) {
                    erros.push(curto(arquivo.name) + ': formato não aceito.');

                    return null;
                }

                if (arquivo.size <= 0 || arquivo.size > lim.max) {
                    erros.push(curto(arquivo.name) + ': passa de ' + lim.rotulo + '.');

                    return null;
                }

                return enviarArquivo(caixa, tipo, arquivo, status, curto(arquivo.name)).then(function (corpo) {
                    if (tipo !== 'video' || !corpo || !corpo.arquivo) {
                        return null;
                    }

                    return capaDoVideo(arquivo).then(function (blob) {
                        return enviarCapa(caixa, corpo.arquivo, blob);
                    });
                }).catch(function (e) {
                    erros.push(curto(arquivo.name) + ': ' + e.message);
                });
            });
        });

        fila.then(function () {
            status.textContent = erros.length ? erros.join(' ') : 'Arquivo(s) anexado(s).';
            input.value = '';
            input.disabled = false;
            atualizarTela(caixa);
        });
    });
})();
