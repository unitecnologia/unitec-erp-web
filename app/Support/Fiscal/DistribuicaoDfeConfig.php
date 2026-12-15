<?php

namespace App\Support\Fiscal;

use App\Models\DfeDistribuicaoControle;
use App\Models\Empresa;
use App\Models\VendasParametro;
use App\Support\Erp\ErpTimezone;
use App\Support\Erp\Nfe\NfeFiscalConfig;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Unitec\FiscalEngine\Exception\FiscalEngineException;
use Unitec\FiscalEngine\Nfe\DfeDistribuidor;
use Unitec\FiscalEngine\Util\ChaveAcesso;

final class DistribuicaoDfeConfig
{
    public const TIPO_NSU = 'nsu';

    public const TIPO_CHAVE = 'chave';

    public const BLOQUEIO_LOCAL = 'local';

    public const BLOQUEIO_656 = '656';

    /** NT 2014.002: 1 hora de espera após 137 / ultNSU = maxNSU e após a rejeição 656. */
    public const ESPERA_SEGUNDOS = 3600;

    /** NT 2014.002 (3.11.4.2): limite de consultas por chave/NSU por hora e por CNPJ. */
    public const LIMITE_PONTUAL_HORA = 20;

    public static function podeConsultar(VendasParametro $parametros, Empresa $empresa): bool
    {
        if (blank($empresa->cnpj)) {
            return false;
        }

        if (NfeFiscalConfig::certificadoAbsolutePath($parametros) === null) {
            return false;
        }

        return $parametros->hasStoredSenhaCertificado();
    }

    /**
     * @param  string  $tipo  'nsu' (distNSU) ou 'chave' (consulta pontual por chave/NSU)
     */
    public static function validarConsulta(VendasParametro $parametros, Empresa $empresa, string $tipo = self::TIPO_NSU): void
    {
        self::validarCertificado($parametros, $empresa);
        self::validarBloqueioSefaz(self::controle($empresa, $parametros), $tipo);
    }

    public static function validarCertificado(VendasParametro $parametros, Empresa $empresa): void
    {
        if (! self::podeConsultar($parametros, $empresa)) {
            throw new FiscalEngineException(
                'Consulta de Distribuição DF-e não configurada. Informe certificado digital e senha nas configurações fiscais.',
            );
        }

        $cnpj = preg_replace('/\D/', '', (string) $empresa->cnpj) ?? '';

        if (strlen($cnpj) !== 14) {
            throw new FiscalEngineException('CNPJ da empresa inválido para consulta na Distribuição DF-e.');
        }
    }

    /**
     * Recusa a consulta SEM chamar a SEFAZ e SEM renovar o prazo (cliques repetidos durante o
     * bloqueio não estendem a espera: na SEFAZ, consultar antes de 1 hora zera a contagem).
     *
     * - Espera local (137 / ultNSU = maxNSU): vale só para distNSU; consulta por chave não depende dela.
     * - Bloqueio 656: vale para qualquer consulta do CNPJ.
     */
    public static function validarBloqueioSefaz(DfeDistribuicaoControle $controle, string $tipo = self::TIPO_NSU): void
    {
        $bloqueadoAte = $controle->bloqueado_ate;

        if (! $bloqueadoAte instanceof Carbon) {
            return;
        }

        if (ErpTimezone::toLocal($bloqueadoAte)->isPast()) {
            self::limparBloqueioSefaz($controle);

            return;
        }

        $proxima = DistribuicaoDfeMensagens::mensagemProximaTentativa($bloqueadoAte);

        if (self::bloqueioEhRejeicao656($controle)) {
            throw new FiscalEngineException(
                trim(DistribuicaoDfeMensagens::consumoIndevido() . ' ' . $proxima),
                DistribuicaoDfeMensagens::CODIGO_BLOQUEIO_656,
            );
        }

        if ($tipo !== self::TIPO_NSU) {
            return;
        }

        throw new FiscalEngineException(
            trim(DistribuicaoDfeMensagens::esperaLocal() . ' ' . $proxima),
            DistribuicaoDfeMensagens::CODIGO_ESPERA_LOCAL,
        );
    }

    /** Registro sem tipo (legado) é tratado como 656 real. */
    public static function bloqueioEhRejeicao656(DfeDistribuicaoControle $controle): bool
    {
        return ($controle->bloqueio_tipo ?: self::BLOQUEIO_656) === self::BLOQUEIO_656;
    }

    /**
     * Espera preventiva de 1 hora após cStat 137 ou ultNSU = maxNSU (NT 2014.002).
     * Nunca rebaixa nem encurta um bloqueio 656 em vigor.
     */
    public static function registrarEsperaLocal(DfeDistribuicaoControle $controle): void
    {
        $atual = $controle->bloqueado_ate;

        if (
            $atual instanceof Carbon
            && ! ErpTimezone::toLocal($atual)->isPast()
            && self::bloqueioEhRejeicao656($controle)
        ) {
            return;
        }

        $controle->update([
            'bloqueado_ate' => ErpTimezone::toLocal()->addSeconds(self::ESPERA_SEGUNDOS),
            'bloqueio_tipo' => self::BLOQUEIO_LOCAL,
        ]);
    }

    /** Rejeição 656 devolvida de fato pela SEFAZ: CNPJ bloqueado por 1 hora. */
    public static function registrarBloqueioConsumoIndevido(DfeDistribuicaoControle $controle): void
    {
        $controle->update([
            'bloqueado_ate' => ErpTimezone::toLocal()->addSeconds(self::ESPERA_SEGUNDOS),
            'bloqueio_tipo' => self::BLOQUEIO_656,
        ]);
    }

    public static function limparBloqueioSefaz(DfeDistribuicaoControle $controle): void
    {
        if ($controle->bloqueado_ate === null && blank($controle->bloqueio_tipo)) {
            return;
        }

        $controle->update([
            'bloqueado_ate' => null,
            'bloqueio_tipo' => null,
        ]);
    }

    /**
     * Consultas pontuais (chave/NSU): no máximo 20 por hora por CNPJ (NT 2014.002, item 3.11.4.2).
     * Janela deslizante; ao atingir o limite a consulta é recusada localmente.
     */
    public static function validarLimitePontual(DfeDistribuicaoControle $controle): void
    {
        $janela = self::janelaPontual($controle);

        if (count($janela) < self::LIMITE_PONTUAL_HORA) {
            return;
        }

        $liberaEm = ErpTimezone::toLocal()->setTimestamp(min($janela) + self::ESPERA_SEGUNDOS);

        throw new FiscalEngineException(
            trim(DistribuicaoDfeMensagens::limitePontual() . ' ' . DistribuicaoDfeMensagens::mensagemProximaTentativa($liberaEm)),
            DistribuicaoDfeMensagens::CODIGO_LIMITE_PONTUAL,
        );
    }

    /** Conta a consulta pontual antes de enviá-la (conservador: falha de rede também ocupa a vaga). */
    public static function registrarConsultaPontual(DfeDistribuicaoControle $controle): void
    {
        $janela = self::janelaPontual($controle);
        $janela[] = ErpTimezone::toLocal()->getTimestamp();

        $controle->update(['pontuais_log' => json_encode(array_values($janela))]);
    }

    /**
     * @return list<int> timestamps das consultas pontuais na última hora
     */
    public static function janelaPontual(DfeDistribuicaoControle $controle): array
    {
        $bruto = json_decode((string) ($controle->pontuais_log ?? ''), true);

        if (! is_array($bruto)) {
            return [];
        }

        $corte = ErpTimezone::toLocal()->getTimestamp() - self::ESPERA_SEGUNDOS;

        return array_values(array_filter(
            array_map('intval', $bruto),
            static fn (int $momento): bool => $momento > $corte,
        ));
    }

    public static function cUfAutor(Empresa $empresa, VendasParametro $parametros): string
    {
        $uf = FiscalEmitenteUf::resolve($empresa, $parametros);

        return ChaveAcesso::cUfFromSigla($uf);
    }

    public static function ultimoNsu(DfeDistribuicaoControle $controle): string
    {
        return DfeDistribuidor::normalizarNsu(trim((string) ($controle->ultimo_nsu ?? '')));
    }

    /**
     * Estado da Distribuição DF-e deste CNPJ no ambiente fiscal em uso (tpAmb 1 produção / 2 homologação).
     * NSU, espera de 1 hora, bloqueio 656, trava e limite pontual são independentes por (CNPJ, ambiente).
     *
     * Primeira vez deste CNPJ no controle: herda o NSU legado de vendas_parametros. CNPJ que já tem
     * outro ambiente registrado começa do zero no novo ambiente (a sequência de NSU é separada na SEFAZ).
     */
    public static function controle(Empresa $empresa, VendasParametro $parametros): DfeDistribuicaoControle
    {
        $cnpj = preg_replace('/\D/', '', (string) $empresa->cnpj) ?? '';
        $tpAmb = NfceFiscalCertificateResolver::tpAmb($parametros);

        $busca = fn (): ?DfeDistribuicaoControle => DfeDistribuicaoControle::query()
            ->where('cnpj', $cnpj)
            ->where('tp_amb', $tpAmb)
            ->first();

        $existente = $busca();

        if ($existente !== null) {
            return $existente;
        }

        $nsu = DfeDistribuicaoControle::query()->where('cnpj', $cnpj)->exists()
            ? '000000000000000'
            : DfeDistribuidor::normalizarNsu((string) ($parametros->dfe_ultimo_nsu ?? ''));

        try {
            return DfeDistribuicaoControle::query()->create([
                'cnpj' => $cnpj,
                'tp_amb' => $tpAmb,
                'ultimo_nsu' => $nsu,
            ]);
        } catch (QueryException $exception) {
            // Outro terminal criou a linha no mesmo instante (chave única cnpj + ambiente).
            return $busca() ?? throw $exception;
        }
    }

    /**
     * NSU da tela de Configurações Fiscais. Respeita o ambiente:
     * - ambiente trocado na tela: o campo NSU mostrado era do ambiente antigo e NÃO é gravado no novo;
     * - NSU editado de fato (diferente do carregado na tela): vale para o ambiente atual e descarta lote pendente;
     * - sem edição: o NSU em vigor (pode ter avançado com a Consulta Lote) é preservado.
     *
     * @return string NSU a espelhar em vendas_parametros.dfe_ultimo_nsu
     */
    public static function nsuDaConfiguracao(
        Empresa $empresa,
        VendasParametro $parametros,
        int $ambienteNovo,
        string $nsuTela,
        string $nsuCarregadoNaTela,
    ): string {
        $nsuTela = DfeDistribuidor::normalizarNsu($nsuTela);
        $cnpj = preg_replace('/\D/', '', (string) $empresa->cnpj) ?? '';

        if (strlen($cnpj) !== 14) {
            return $nsuTela;
        }

        $ambienteMudou = (int) $parametros->ambiente !== $ambienteNovo;

        // Controle do ambiente que ficará em uso (cria herdando/zerando conforme a regra de controle()).
        $paraNovo = clone $parametros;
        $paraNovo->ambiente = $ambienteNovo;
        $controle = self::controle($empresa, $paraNovo);

        if ($ambienteMudou) {
            return self::ultimoNsu($controle);
        }

        if ($nsuTela !== DfeDistribuidor::normalizarNsu($nsuCarregadoNaTela) && $nsuTela !== self::ultimoNsu($controle)) {
            $controle->update(['ultimo_nsu' => $nsuTela, 'lote_pendente' => null, 'lote_pendente_falhas' => 0]);

            return $nsuTela;
        }

        return self::ultimoNsu($controle);
    }
}