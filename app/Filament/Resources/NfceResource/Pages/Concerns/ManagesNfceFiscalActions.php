<?php

namespace App\Filament\Resources\NfceResource\Pages\Concerns;

use App\Models\Empresa;
use App\Models\PdvVendaNfce;
use App\Models\VendasParametro;
use App\Support\Erp\Nfce\NfceEmpresaEscopo;
use App\Support\Erp\Nfce\NfceSubstituicaoPendente;
use App\Support\Erp\Pdv\PdvEstornoMotivo;
use App\Support\Erp\Pdv\PdvNfceCupomPrinter;
use App\Support\Erp\Pdv\PdvNfceFiscalMensagens;
use App\Support\Erp\Vendas\EstornarVendaService;
use App\Support\ContadorCloud\ContadorCloudSyncService;
use App\Support\Fiscal\NfceConflito539ConfirmacaoPendenteException;
use App\Support\Fiscal\NfceNumeracao;
use App\Support\Fiscal\NfceRecuperarConferenciaService;
use App\Support\Fiscal\NfceSubstituicaoService;
use App\Support\Fiscal\PdvNfceConsultaService;
use App\Support\Fiscal\PdvNfceEmissionService;
use App\Support\Fiscal\PdvNfceInutilizacaoService;
use App\Support\Fiscal\PdvNfceTransmissaoService;
use DomainException;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\Log;
use Throwable;
use Unitec\FiscalEngine\Exception\FiscalEngineException;

trait ManagesNfceFiscalActions
{
    use ManagesNfceBulkTransmit;
    public ?string $nfceFiscalModal = null;

    public string $nfceCancelJustificativa = '';

    public string $nfceInutilizarSerie = '1';

    public string $nfceInutilizarNumeroIni = '';

    public string $nfceInutilizarNumeroFim = '';

    public string $nfceInutilizarJustificativa = '';

    public string $nfceInutilizarOrigem = '';

    /** Detalhe do conflito 539/526 exibido no modal de confirmação manual (F5). */
    public string $nfceConfirmConflito539Mensagem = '';

    public ?int $nfceConfirmConflito539Id = null;

    public ?string $nfceConfirmConflito539Chave = null;

    /** Substituta (registro antigo) cuja original aguarda confirmação de cancelamento/inutilização. */
    public ?int $nfceRegularizarOriginalId = null;

    public string $nfceRegularizarOriginalMensagem = '';

    public function cancelarNfce(): void
    {
        if (! $this->nfcePodeExecutar('nfce.cancel')) {
            return;
        }

        $id = $this->highlightedRecordIdOrNotify('cancelar');
        if (! $id) {
            return;
        }

        $nfce = $this->findNfceNoEscopo($id, ['pdvVenda']);

        if (! $nfce) {
            $this->notifyNfceWarning('NFC-e não encontrada.');

            return;
        }

        if ($nfce->status === PdvVendaNfce::STATUS_CANCELADA) {
            $this->notifyNfceWarning('Esta NFC-e já está cancelada.');

            return;
        }

        if ($nfce->status !== PdvVendaNfce::STATUS_AUTORIZADA && ! $nfce->simulada) {
            $this->notifyNfceWarning('Somente NFC-e autorizada pode ser cancelada.');

            return;
        }

        if (! $nfce->pdvVenda) {
            $this->notifyNfceWarning('NFC-e sem venda vinculada.');

            return;
        }

        $this->nfceCancelJustificativa = PdvEstornoMotivo::MOTIVO_AUTOMATICO;
        $this->nfceFiscalModal = 'cancelar';
    }

    public function confirmCancelarNfce(): void
    {
        if (! $this->nfcePodeExecutar('nfce.cancel')) {
            return;
        }

        $id = $this->highlightedRecordId;
        $nfce = $this->findNfceNoEscopo($id ? (int) $id : null, ['pdvVenda']);
        $venda = $nfce?->pdvVenda;
        $empresa = $this->resolveNfceEmpresa($nfce);
        $motivo = PdvEstornoMotivo::normalize($this->nfceCancelJustificativa);
        $erroMotivo = PdvEstornoMotivo::validate($motivo);

        if (! $nfce || ! $venda || ! $empresa) {
            $this->closeNfceFiscalModal();
            $this->notifyNfceWarning('Não foi possível localizar os dados para cancelamento.');

            return;
        }

        if ($erroMotivo !== null) {
            $this->notifyNfceWarning($erroMotivo);

            return;
        }

        try {
            $result = (new EstornarVendaService())->fromPdvVenda(
                $venda,
                $motivo,
                EstornarVendaService::ORIGEM_NFCE_LISTA,
                $empresa,
            );
        } catch (DomainException $exception) {
            $this->notifyNfceWarning($exception->getMessage());

            return;
        } catch (FiscalEngineException $exception) {
            $this->notifyNfceFiscalError($exception);

            return;
        }

        $this->closeNfceFiscalModal();
        $this->resetTable();

        $protocolo = $result->protocoloCancelamento;
        $body = match (true) {
            $result->somenteFiscal => (filled($protocolo) ? 'Protocolo: '.$protocolo.' — ' : '')
                .'NFC-e de regularização cancelada. A venda original não foi alterada e volta para a Regularização (F9).',
            filled($protocolo) => 'Protocolo: '.$protocolo.' — venda estornada (estoque, financeiro e logística).',
            default => 'NFC-e cancelada e venda estornada.',
        };

        $this->sinalizarSefazConcluido();

        Notification::make()
            ->title('NFC-e cancelada com sucesso.')
            ->body($body)
            ->success()
            ->send();

        if (filled($protocolo) && $venda->id) {
            $this->js(PdvNfceCupomPrinter::livewireOpenProtocoloCancelamentoJs((int) $venda->id));
        }
    }

    public function recuperarNfce(): void
    {
        if (! $this->nfcePodeExecutar()) {
            return;
        }

        $ids = $this->resolveNfceIdsParaTransmitir();

        if ($ids === []) {
            $this->notifyNfceWarning('Selecione uma NFC-e para consultar na SEFAZ.');

            return;
        }

        $service = new PdvNfceConsultaService();
        $ok = 0;
        $erros = 0;
        $primeiraMensagemErro = null;
        $primeiraExcecaoFiscal = null;
        $primeiraEtapaErro = null;
        $ultimoStatus = null;
        $ultimoMotivo = null;
        $ultimoResumoConferencia = null;
        $conferenciaExigeIntervencao = false;
        $conferenciaService = app(NfceRecuperarConferenciaService::class);

        foreach ($ids as $id) {
            $nfce = $this->findNfceNoEscopo($id);
            $empresa = $this->resolveNfceEmpresa($nfce);

            if (! $nfce || ! $empresa) {
                $erros++;
                $primeiraMensagemErro ??= 'Não foi possível localizar a NFC-e para consulta.';
                $primeiraEtapaErro ??= 'validacao';

                continue;
            }

            try {
                $nfce = $service->recuperar($nfce, $empresa);

                // Duplicidade (539/613): F4 também tenta a chave conflitante e protege a numeração.
                if ($nfce->status === PdvVendaNfce::STATUS_DUPLICIDADE) {
                    $nfce = (new PdvNfceEmissionService())->tentarResolverDuplicidade(
                        $nfce,
                        $empresa,
                        VendasParametro::forEmpresa((int) $empresa->id),
                    );
                }

                // Conferência produto + pagamento somente após status real da SEFAZ
                // (e após resolver duplicidade → se ficou autorizada, nada é alterado).
                $conferencia = $conferenciaService->conferirEAtualizar($nfce);
                if ($conferencia->temAlteracoesOuAvisos() || $conferencia->executada || $conferencia->motivoPula !== '') {
                    $ultimoResumoConferencia = $conferencia->resumoNotificacao();
                }
                if ($conferencia->exigeIntervencao()) {
                    $conferenciaExigeIntervencao = true;
                }

                $ok++;
                $ultimoStatus = (string) $nfce->status;
                $ultimoMotivo = trim((string) ($nfce->motivo_rejeicao ?? ''));
                $this->nfceSelecionadosTransmitir = array_values(array_filter(
                    $this->nfceSelecionadosTransmitir,
                    fn (string $value): bool => $value !== (string) $id,
                ));
            } catch (Throwable $exception) {
                $erros++;
                $mensagem = trim($exception->getMessage());
                if ($mensagem === '') {
                    $mensagem = $exception::class;
                }

                $primeiraMensagemErro ??= $mensagem;
                $primeiraEtapaErro ??= $this->etapaDaFalhaFiscal($exception);

                if ($exception instanceof FiscalEngineException) {
                    $primeiraExcecaoFiscal ??= $exception;
                }

                Log::warning('NFC-e consulta SEFAZ falhou', [
                    'nfce_id' => $nfce->id,
                    'numero' => $nfce->numero,
                    'chave' => $nfce->chave,
                    'message' => $mensagem,
                ]);
            }
        }

        $this->resetTable();

        if ($ok === 0 && $primeiraExcecaoFiscal instanceof FiscalEngineException) {
            $this->notifyNfceFiscalError($primeiraExcecaoFiscal);

            return;
        }

        if ($ok === 0) {
            $this->notifyNfceWarning($primeiraMensagemErro ?: 'Nenhuma NFC-e foi consultada na SEFAZ.', $primeiraEtapaErro ?? 'sefaz');

            return;
        }

        if ($erros === 0) {
            $this->sinalizarSefazConcluido();
        } else {
            $this->sinalizarSefazFalha(
                "{$ok} consultada(s), {$erros} com erro.".(filled($primeiraMensagemErro) ? ' '.$primeiraMensagemErro : ''),
                $primeiraEtapaErro ?? 'sefaz',
            );
        }

        if ($ok === 1 && $erros === 0) {
            $body = 'Status: '.mb_strtoupper((string) $ultimoStatus, 'UTF-8');
            if (filled($ultimoMotivo)) {
                $body .= ' — '.$ultimoMotivo;
            }
            if (filled($ultimoResumoConferencia)) {
                $body .= "\n\n".$ultimoResumoConferencia;
            }

            $notification = Notification::make()
                ->title($conferenciaExigeIntervencao
                    ? 'Consulta SEFAZ concluída — há divergências que exigem intervenção.'
                    : 'Consulta SEFAZ concluída.')
                ->body($body);

            if ($conferenciaExigeIntervencao) {
                $notification->warning();
            } else {
                $notification->success();
            }

            $notification->send();

            return;
        }

        $notification = Notification::make()
            ->title($erros > 0
                ? "{$ok} consultada(s), {$erros} com erro."
                : ($conferenciaExigeIntervencao
                    ? "{$ok} NFC-e consultadas — há divergências que exigem intervenção."
                    : "{$ok} NFC-e consultadas na SEFAZ."));

        $bodyMulti = '';
        if ($erros > 0 && filled($primeiraMensagemErro)) {
            $bodyMulti = $primeiraMensagemErro;
        }
        if (filled($ultimoResumoConferencia)) {
            $bodyMulti = trim($bodyMulti."\n\n".$ultimoResumoConferencia);
        }
        if ($bodyMulti !== '') {
            $notification->body($bodyMulti);
        }

        if ($erros > 0 || $conferenciaExigeIntervencao) {
            $notification->warning();
        } else {
            $notification->success();
        }

        $notification->send();
    }

    public function transmitirNfce(): void
    {
        if (! $this->nfcePodeExecutar()) {
            return;
        }

        $ids = $this->resolveNfceIdsParaTransmitir();

        if ($ids === []) {
            $this->notifyNfceWarning('Selecione uma NFC-e em contingência, gravada, rejeitada ou duplicidade para transmitir.');

            return;
        }

        $empresa = $this->resolveNfceEmpresa();

        if (! $empresa) {
            $this->notifyNfceWarning('Empresa não configurada para transmissão fiscal.');

            return;
        }

        // Internet voltou (usuário vai à SEFAZ): reenvia falhas do portal (contingência que não subiu).
        ContadorCloudSyncService::agendarRetryAutomatico((int) $empresa->id);

        $service = new PdvNfceTransmissaoService();
        $transmitidas = 0;
        $erros = 0;
        $ultimoProtocolo = null;
        $primeiraExcecaoFiscal = null;
        $primeiraMensagemErro = null;
        $primeiraEtapaErro = null;
        $originais = ['pendentes' => [], 'regularizadas' => [], 'confirmar' => []];

        foreach ($ids as $id) {
            $nfce = $this->findNfceNoEscopo($id);

            if (! $nfce) {
                $erros++;
                $primeiraMensagemErro ??= 'NFC-e não encontrada.';
                $primeiraEtapaErro ??= 'validacao';

                continue;
            }

            $atualizadaEm = $nfce->updated_at;
            $originalPendente = NfceSubstituicaoPendente::existe((int) $nfce->id);
            $soRegularizacao = $originalPendente && $nfce->status !== PdvVendaNfce::STATUS_CONTINGENCIA;

            try {
                $nfce = $service->transmitir($nfce, $empresa);

                if ($originalPendente) {
                    $this->coletarRegularizacaoOriginal($nfce, $originais);
                }

                if (! $soRegularizacao) {
                    $transmitidas++;
                    $ultimoProtocolo = $nfce->protocolo;
                }
                $this->nfceSelecionadosTransmitir = array_values(array_filter(
                    $this->nfceSelecionadosTransmitir,
                    fn (string $value): bool => $value !== (string) $id,
                ));
            } catch (NfceConflito539ConfirmacaoPendenteException $exception) {
                // Uma nota por vez: abre modal de confirmação manual (F5) e interrompe o lote.
                $this->abrirConfirmacaoConflito539($exception);
                $this->resetTable();

                return;
            } catch (Throwable $exception) {
                $erros++;
                $mensagem = trim($exception->getMessage());
                if ($mensagem === '') {
                    $mensagem = $exception::class;
                }

                $primeiraMensagemErro ??= $mensagem;
                $primeiraEtapaErro ??= $this->etapaDaFalhaFiscal($exception);

                if ($exception instanceof FiscalEngineException) {
                    $primeiraExcecaoFiscal ??= $exception;
                }

                Log::warning('NFC-e transmissão falhou', [
                    'nfce_id' => $nfce->id,
                    'numero' => $nfce->numero,
                    'chave' => $nfce->chave,
                    'message' => $mensagem,
                ]);

                try {
                    $nfce->refresh();

                    // O serviço já gravou status/motivo fiscal (ex.: chave citada na 539): não sobrescrever.
                    if ($nfce->updated_at == $atualizadaEm) {
                        $nfce->forceFill([
                            'motivo_rejeicao' => mb_substr($mensagem, 0, 2000, 'UTF-8'),
                        ])->save();
                    }
                } catch (Throwable) {
                }
            }
        }

        $this->resetTable();
        $this->notifyRegularizacaoOriginais($originais);

        if ($erros > 0 && $transmitidas === 0 && $primeiraExcecaoFiscal instanceof FiscalEngineException) {
            $this->notifyNfceFiscalError($primeiraExcecaoFiscal);
            $this->abrirConfirmacaoRegularizacaoOriginal($originais['confirmar']);

            return;
        }

        // F5 só concluiu (ou tentou concluir) a regularização de originais: o aviso acima já explica.
        if ($transmitidas === 0 && $erros === 0
            && ($originais['pendentes'] !== [] || $originais['regularizadas'] !== [] || $originais['confirmar'] !== [])) {
            if ($originais['confirmar'] !== []) {
                $this->abrirConfirmacaoRegularizacaoOriginal($originais['confirmar']);
            } elseif ($originais['pendentes'] === []) {
                $this->sinalizarSefazConcluido();
            } else {
                $this->sinalizarSefazFalha($originais['pendentes'][0]);
            }

            return;
        }

        $this->notifyNfceTransmitirResumo($transmitidas, $erros, $ultimoProtocolo, $primeiraMensagemErro);

        if ($transmitidas > 0 && $erros === 0) {
            $this->sinalizarSefazConcluido();
        } else {
            $this->sinalizarSefazFalha(
                ($transmitidas > 0 ? "{$transmitidas} transmitida(s), {$erros} com erro. " : '')
                    .($primeiraMensagemErro ?: 'Nenhuma NFC-e foi transmitida.'),
                $primeiraEtapaErro ?? 'sefaz',
            );
        }

        $this->abrirConfirmacaoRegularizacaoOriginal($originais['confirmar']);
    }

    /**
     * @param  array{pendentes: list<string>, regularizadas: list<string>, confirmar: list<array{id: int, texto: string}>}  $originais
     */
    private function coletarRegularizacaoOriginal(PdvVendaNfce $substituta, array &$originais): void
    {
        $linha = NfceSubstituicaoPendente::resultado((int) $substituta->id);

        if ($linha === null) {
            return;
        }

        $texto = 'NFC-e nº '.$substituta->numero.', original nº '.$linha->numero.': '.trim((string) $linha->ultimo_retorno);

        if ($linha->situacao !== NfceSubstituicaoService::PENDENTE) {
            $originais['regularizadas'][] = $texto;
        } elseif (NfceSubstituicaoService::aguardaConfirmacao($linha->ultimo_retorno)) {
            $originais['confirmar'][] = ['id' => (int) $substituta->id, 'texto' => $texto];
        } else {
            $originais['pendentes'][] = $texto;
        }
    }

    /**
     * Uma por vez (como o conflito 539): o operador confirma ou fecha; fechar mantém a original pendente.
     *
     * @param  list<array{id: int, texto: string}>  $confirmar
     */
    private function abrirConfirmacaoRegularizacaoOriginal(array $confirmar): void
    {
        if ($confirmar === []) {
            return;
        }

        $this->nfceRegularizarOriginalId = $confirmar[0]['id'];
        $this->nfceRegularizarOriginalMensagem = $confirmar[0]['texto'];
        $this->nfceFiscalModal = 'regularizarOriginal';
        $this->highlightedRecordId = $confirmar[0]['id'];
    }

    public function confirmarRegularizacaoOriginal(): void
    {
        if (! $this->nfcePodeExecutar('nfce.cancel')) {
            return;
        }

        $id = $this->nfceRegularizarOriginalId;
        $nfce = $id !== null ? $this->findNfceNoEscopo($id) : null;
        $empresa = $nfce ? $this->resolveNfceEmpresa($nfce) : null;

        if (! $nfce || ! $empresa) {
            $this->closeNfceFiscalModal();
            $this->notifyNfceWarning('Não foi possível localizar a NFC-e substituta para regularizar a original.');

            return;
        }

        try {
            $resultado = (new PdvNfceTransmissaoService())->confirmarRegularizacaoOriginal($nfce, $empresa);
        } catch (FiscalEngineException $exception) {
            $this->closeNfceFiscalModal();
            $this->notifyNfceFiscalError($exception);

            return;
        } catch (Throwable $exception) {
            $this->closeNfceFiscalModal();
            $this->notifyNfceWarning(trim($exception->getMessage()) ?: $exception::class);

            return;
        }

        $this->closeNfceFiscalModal();
        $this->resetTable();

        if ($resultado === null) {
            $this->notifyNfceWarning('Não há original pendente de regularização para esta NFC-e.');

            return;
        }

        $texto = 'NFC-e nº '.$nfce->numero.', original nº '.$resultado['numero'].': '.trim($resultado['retorno']);

        if ($resultado['situacao'] === NfceSubstituicaoService::PENDENTE) {
            $this->sinalizarSefazFalha($texto);

            Notification::make()
                ->title('Original ainda pendente — nada foi cancelado ou inutilizado.')
                ->body($texto)
                ->warning()
                ->persistent()
                ->send();

            return;
        }

        $this->sinalizarSefazConcluido();

        Notification::make()
            ->title('Original sem resposta regularizada na SEFAZ.')
            ->body($texto)
            ->success()
            ->send();
    }

    /**
     * @param  array{pendentes: list<string>, regularizadas: list<string>, confirmar: list<array{id: int, texto: string}>}  $originais
     */
    private function notifyRegularizacaoOriginais(array $originais): void
    {
        if ($originais['pendentes'] !== []) {
            Notification::make()
                ->title('Original sem resposta ainda pendente — a NFC-e continua na aba Contingência.')
                ->body(implode("\n", $originais['pendentes'])."\nUse F5 | Transmitir novamente para concluir.")
                ->warning()
                ->persistent()
                ->send();
        }

        if ($originais['regularizadas'] !== []) {
            Notification::make()
                ->title('Original sem resposta regularizada na SEFAZ.')
                ->body(implode("\n", $originais['regularizadas']))
                ->success()
                ->send();
        }
    }

    public function inutilizarNfce(): void
    {
        if (! $this->nfcePodeExecutar('nfce.cancel')) {
            return;
        }

        $this->nfceInutilizarSerie = '1';
        $this->nfceInutilizarNumeroIni = '';
        $this->nfceInutilizarNumeroFim = '';
        $this->nfceInutilizarJustificativa = '';
        $this->nfceInutilizarOrigem = '';

        $marcadas = NfceEmpresaEscopo::filtrarIds($this->nfceSelecionadosTransmitir, $this->empresaIdAtiva());

        if (count($marcadas) > 1) {
            $this->nfceInutilizarOrigem = count($marcadas).' NFC-e marcadas — informe a faixa manualmente.';
            $this->nfceFiscalModal = 'inutilizar';

            return;
        }

        $id = $marcadas[0] ?? ($this->highlightedRecordId ? (int) $this->highlightedRecordId : null);
        $nfce = $id ? $this->findNfceNoEscopo((int) $id) : null;

        if ($nfce) {
            $motivo = $this->motivoNfceNaoInutilizavel($nfce);

            if ($motivo !== null) {
                $this->notifyNfceWarning($motivo);

                return;
            }

            $numero = (string) (int) $nfce->numero;
            $this->nfceInutilizarSerie = (string) NfceNumeracao::serieInt($nfce->serie);
            $this->nfceInutilizarNumeroIni = $numero;
            $this->nfceInutilizarNumeroFim = $numero;
            $this->nfceInutilizarOrigem = 'Preenchido com a NFC-e nº '.$numero.' selecionada.';
        }

        $this->nfceFiscalModal = 'inutilizar';
    }

    /** Motivo local para não inutilizar o número desta NFC-e (null = pode seguir para a SEFAZ). */
    protected function motivoNfceNaoInutilizavel(PdvVendaNfce $nfce): ?string
    {
        $rotulo = 'NFC-e nº '.((int) $nfce->numero ?: '—');

        if ($nfce->simulada) {
            return $rotulo.' '.NfceNumeracao::motivoStatusNaoInutilizavel(PdvVendaNfce::STATUS_SIMULADA).'.';
        }

        $motivo = NfceNumeracao::motivoStatusNaoInutilizavel((string) $nfce->status);

        if ($motivo !== null) {
            return $rotulo.' '.$motivo.'.';
        }

        if ((int) $nfce->numero < 1) {
            return $rotulo.' não possui número fiscal para inutilizar.';
        }

        $empresa = $this->resolveNfceEmpresa($nfce);

        if ($empresa && filled($nfce->ambiente)) {
            $ambienteAtual = NfceNumeracao::ambiente(VendasParametro::forEmpresa((int) $empresa->id));

            if ((int) $nfce->ambiente !== $ambienteAtual) {
                $nome = fn (int $a): string => $a === 1 ? 'produção' : 'homologação';

                return $rotulo.' foi emitida em '.$nome((int) $nfce->ambiente).' e o ambiente fiscal atual é '.$nome($ambienteAtual).'.';
            }
        }

        return null;
    }

    public function confirmInutilizarNfce(): void
    {
        if (! $this->nfcePodeExecutar('nfce.cancel')) {
            return;
        }

        $empresa = $this->resolveNfceEmpresa();

        if (! $empresa) {
            $this->closeNfceFiscalModal();
            $this->notifyNfceWarning('Empresa não configurada para inutilização fiscal.');

            return;
        }

        $serie = NfceNumeracao::serieInt($this->nfceInutilizarSerie);
        $numeroIni = (int) $this->nfceInutilizarNumeroIni;
        $numeroFim = (int) ($this->nfceInutilizarNumeroFim !== '' ? $this->nfceInutilizarNumeroFim : $this->nfceInutilizarNumeroIni);

        try {
            NfceNumeracao::verificarFaixaInutilizavel(
                (int) $empresa->id,
                $serie,
                VendasParametro::forEmpresa((int) $empresa->id),
                $numeroIni,
                $numeroFim,
            );
        } catch (FiscalEngineException $exception) {
            $this->notifyNfceWarning($exception->getMessage());

            return;
        }

        try {
            $response = (new PdvNfceInutilizacaoService())->inutilizar(
                $empresa,
                $serie,
                $numeroIni,
                $numeroFim,
                $this->nfceInutilizarJustificativa,
            );
        } catch (FiscalEngineException $exception) {
            $this->notifyNfceFiscalError($exception);

            return;
        }

        $this->closeNfceFiscalModal();
        $this->sinalizarSefazConcluido();

        Notification::make()
            ->title('Numeração inutilizada com sucesso.')
            ->body(sprintf(
                'Série %d — notas %d a %d. Protocolo: %s',
                $response->serie,
                $response->numeroInicial,
                $response->numeroFinal,
                $response->protocolo ?: '—',
            ))
            ->success()
            ->send();
    }

    public function closeNfceFiscalModal(): void
    {
        $this->nfceFiscalModal = null;
        $this->nfceCancelJustificativa = '';
        $this->nfceInutilizarJustificativa = '';
        $this->nfceInutilizarOrigem = '';
        $this->nfceConfirmConflito539Mensagem = '';
        $this->nfceConfirmConflito539Id = null;
        $this->nfceConfirmConflito539Chave = null;
        $this->nfceRegularizarOriginalId = null;
        $this->nfceRegularizarOriginalMensagem = '';
    }

    protected function abrirConfirmacaoConflito539(NfceConflito539ConfirmacaoPendenteException $exception): void
    {
        $this->nfceConfirmConflito539Id = $exception->nfceId;
        $this->nfceConfirmConflito539Chave = $exception->chaveConflitante;
        $this->nfceConfirmConflito539Mensagem = trim($exception->getMessage());
        $this->nfceFiscalModal = 'conflito539';
        $this->highlightedRecordId = $exception->nfceId;

        $this->sinalizarSefazFalha($exception->getMessage(), 'validacao');

        Notification::make()
            ->title('Conflito de numeração (539): a troca de número exige sua confirmação.')
            ->body('Nada foi enviado. Confira o conflito no modal: F5 confirma a emissão com novo número; ESC mantém o número atual. A venda e documentos autorizados são preservados.')
            ->warning()
            ->send();
    }

    public function confirmarConflito539ETransmitir(): void
    {
        if (! $this->nfcePodeExecutar()) {
            return;
        }

        $id = $this->nfceConfirmConflito539Id;
        if ($id === null) {
            $this->closeNfceFiscalModal();
            $this->notifyNfceWarning('Nenhuma NFC-e pendente de confirmação de conflito 539.');

            return;
        }

        $nfce = $this->findNfceNoEscopo($id);
        $empresa = $this->resolveNfceEmpresa($nfce);

        if (! $nfce || ! $empresa) {
            $this->closeNfceFiscalModal();
            $this->notifyNfceWarning('Não foi possível localizar a NFC-e para renumeração.');

            return;
        }

        try {
            $nfce = (new PdvNfceTransmissaoService())->transmitir(
                $nfce,
                $empresa,
                confirmacaoManualConflito539: true,
            );
        } catch (NfceConflito539ConfirmacaoPendenteException $exception) {
            $this->abrirConfirmacaoConflito539($exception);

            return;
        } catch (FiscalEngineException $exception) {
            $this->notifyNfceFiscalError($exception);

            return;
        } catch (Throwable $exception) {
            $this->notifyNfceWarning(trim($exception->getMessage()) ?: $exception::class);

            return;
        }

        $this->closeNfceFiscalModal();
        $this->resetTable();
        $this->sinalizarSefazConcluido();

        Notification::make()
            ->title('NFC-e renumerada e transmitida após confirmação do conflito 539.')
            ->body('Nº '.$nfce->numero.' — status: '.mb_strtoupper((string) $nfce->status, 'UTF-8')
                .(filled($nfce->protocolo) ? ' — protocolo '.$nfce->protocolo : ''))
            ->success()
            ->send();
    }

    protected function resolveNfceEmpresa(?PdvVendaNfce $nfce = null): ?Empresa
    {
        if ($nfce?->empresa_id) {
            $empresa = Empresa::query()->find($nfce->empresa_id);

            if ($empresa) {
                return $empresa;
            }
        }

        $empresaId = $this->empresaIdAtiva();

        return $empresaId
            ? Empresa::query()->whereKey($empresaId)->where('ativo', true)->first()
            : null;
    }

    /** Indicador SEFAZ (erp-sefaz-progress.js): sem este sinal a resposta é tratada como falha. */
    protected function sinalizarSefazConcluido(): void
    {
        $this->dispatch('erp-sefaz-resultado', ok: true);
    }

    /**
     * Falha para o indicador SEFAZ: mensagem real e etapa onde parou (chaves de nfce/fiscal-progress).
     *
     * @param  'validacao'|'assinatura'|'sefaz'|'pos'  $etapa
     */
    protected function sinalizarSefazFalha(string $mensagem, string $etapa = 'sefaz'): void
    {
        $this->dispatch(
            'erp-sefaz-resultado',
            ok: false,
            etapa: $etapa,
            mensagem: mb_substr(trim($mensagem), 0, 600, 'UTF-8'),
        );
    }

    /** Em que etapa a exceção fiscal parou (retorno da SEFAZ, certificado/assinatura ou checagem local). */
    protected function etapaDaFalhaFiscal(Throwable $exception): string
    {
        if (! $exception instanceof FiscalEngineException) {
            return 'sefaz';
        }

        $mensagem = mb_strtolower($exception->getMessage(), 'UTF-8');

        if (filled($exception->sefazCodigo ?? null) || preg_match('/\[cstat\s+\d+\]/', $mensagem) === 1) {
            return 'sefaz';
        }

        if (preg_match('/certificad|assinat|\.pfx|senha do certificado/u', $mensagem) === 1) {
            return 'assinatura';
        }

        if (preg_match('/bloquead|inválid|invalid|informe |selecione|faixa|já pertence|justificativa|não encontrad|máximo/u', $mensagem) === 1) {
            return 'validacao';
        }

        return 'sefaz';
    }

    protected function notifyNfceWarning(string $message, string $etapa = 'validacao'): void
    {
        $this->sinalizarSefazFalha($message, $etapa);

        Notification::make()
            ->title($message)
            ->warning()
            ->send();
    }

    protected function notifyNfceFiscalError(FiscalEngineException $exception): void
    {
        $empresa = $this->resolveNfceEmpresa();
        $uf = \App\Support\Fiscal\FiscalEmitenteUf::tryResolve($empresa);
        $resolvido = PdvNfceFiscalMensagens::resolver($exception, 'nfce', $uf);

        $this->sinalizarSefazFalha(
            trim($resolvido['titulo'].($resolvido['corpo'] !== null ? ' — '.$resolvido['corpo'] : '')),
            $this->etapaDaFalhaFiscal($exception),
        );

        $notification = Notification::make()
            ->title($resolvido['titulo'])
            ->danger();

        if ($resolvido['corpo'] !== null) {
            $notification->body($resolvido['corpo']);
        }

        $notification->send();
    }
}
