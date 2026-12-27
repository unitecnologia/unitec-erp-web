<?php

namespace App\Support\Erp\Pdv;

use App\Models\Terminal;
use App\Support\Erp\EmpresaParametros;
use App\Support\Erp\ErpContext;

final class PdvFinalizarOperacao
{
    public const PEDIDO = 'pedido';

    public const NFCE_CONTINGENCIA = 'nfce_contingencia';

    public const NFCE_TRANSMITIR = 'nfce_transmitir';

    public const FINALIZAR = 'finalizar';

    public const NFE_55 = 'nfe_55';

    /**
     * Botões de fechamento conforme flags do terminal (exibe_f3 … exibe_f6).
     *
     * @return list<array{key: string, atalho: string, label: string, fiscal: bool, primary: bool}>
     */
    public static function botoes(?Terminal $terminal): array
    {
        $atalhoConcluir = EmpresaParametros::atalhoConcluirVenda(ErpContext::currentEmpresaId());

        if ($terminal === null) {
            return [self::botaoPedido($atalhoConcluir, 'Concluir', true)];
        }

        $botoes = [];

        if ($terminal->exibe_f3) {
            $botoes[] = [
                'key' => self::NFCE_CONTINGENCIA,
                'atalho' => 'F3',
                'label' => 'NFCe Contingência',
                'fiscal' => true,
                'primary' => false,
            ];
        }

        if ($terminal->exibe_f4) {
            $botoes[] = [
                'key' => self::NFCE_TRANSMITIR,
                'atalho' => 'F4',
                'label' => 'NFCe Online Transmitir',
                'fiscal' => true,
                'primary' => false,
            ];
        }

        if ($terminal->exibe_f5) {
            $botoes[] = [
                'key' => self::PEDIDO,
                'atalho' => 'F5',
                'label' => 'Pedido',
                'fiscal' => false,
                'primary' => false,
            ];
        }

        if ($terminal->exibe_f6) {
            $botoes[] = [
                'key' => self::FINALIZAR,
                'atalho' => 'F6',
                'label' => 'Finalizar',
                'fiscal' => true,
                'primary' => false,
            ];
        }

        if ($botoes === []) {
            return [self::botaoPedido($atalhoConcluir, 'Concluir', true)];
        }

        if (count($botoes) === 1) {
            $botoes[0]['primary'] = true;

            if ($botoes[0]['key'] === self::PEDIDO && $botoes[0]['atalho'] === 'F5') {
                $botoes[0]['atalho'] = $atalhoConcluir;
                $botoes[0]['label'] = 'Concluir';
            }
        }

        return $botoes;
    }

    public static function operacaoUnica(?Terminal $terminal): ?string
    {
        $botoes = self::botoes($terminal);

        return count($botoes) === 1 ? $botoes[0]['key'] : null;
    }

    public static function operacaoPermitida(?Terminal $terminal, string $operacao): bool
    {
        foreach (self::botoes($terminal) as $botao) {
            if ($botao['key'] === $operacao) {
                return true;
            }
        }

        return false;
    }

    public static function isFiscal(string $operacao): bool
    {
        return match ($operacao) {
            self::NFCE_CONTINGENCIA, self::NFCE_TRANSMITIR, self::FINALIZAR => true,
            default => false,
        };
    }

    public static function isNfe55(string $operacao): bool
    {
        return $operacao === self::NFE_55;
    }

    /**
     * Confirmação ANTES de gravar (legado Pedido). Mantido por compatibilidade;
     * o PDV pergunta depois da venda via solicitaConfirmacaoImpressaoApos().
     */
    public static function solicitaConfirmacaoImpressao(string $operacao, bool $perguntarImprimir = true): bool
    {
        return false;
    }

    /**
     * Após gravar a venda: NFC-e, Pedido e Finalizar.
     * Com "Perguntar Imprimir" desmarcado no terminal, não pergunta: imprime direto.
     */
    public static function solicitaConfirmacaoImpressaoApos(string $operacao, bool $perguntarImprimir = true): bool
    {
        return $perguntarImprimir && in_array($operacao, [
            self::PEDIDO,
            self::NFCE_TRANSMITIR,
            self::NFCE_CONTINGENCIA,
            self::FINALIZAR,
        ], true);
    }

    public static function mensagemStub(string $operacao): string
    {
        return match ($operacao) {
            self::NFCE_TRANSMITIR => 'Configure certificado, CSC e responsável técnico para emitir NFC-e real.',
            self::FINALIZAR => 'Configure a emissão fiscal real antes de finalizar com NFC-e.',
            default => 'Emissão fiscal real não configurada.',
        };
    }

    public static function tituloStub(string $operacao): string
    {
        return match ($operacao) {
            self::NFCE_CONTINGENCIA => 'NFC-e — Contingência',
            self::NFCE_TRANSMITIR => 'NFC-e',
            self::FINALIZAR => 'Finalizar',
            default => 'NFC-e',
        };
    }

    /**
     * @return array{key: string, atalho: string, label: string, fiscal: bool, primary: bool}
     */
    private static function botaoPedido(string $atalho, string $label, bool $primary): array
    {
        return [
            'key' => self::PEDIDO,
            'atalho' => $atalho,
            'label' => $label,
            'fiscal' => false,
            'primary' => $primary,
        ];
    }
}
