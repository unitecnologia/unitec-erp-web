<?php

namespace App\Support\TikTokShop;

/**
 * Descrição dos eventos de rastreamento em português. A TikTok devolve o texto no idioma da transportadora
 * (muitas vezes em inglês); aqui os casos conhecidos são traduzidos e o que não for reconhecido é exibido como veio.
 */
final class TiktokRastreioTexto
{
    /** Já está em português: não mexer. */
    private const JA_PORTUGUES = '/\b(entreg|pacote|encomenda|objeto|saiu|chegou|postad|tr[aâ]nsito|unidade|destinat|coleta|devolu)/iu';

    /** @var list<array{0: string, 1: string}> padrão (ordem importa: do mais específico ao mais geral) → texto */
    private const REGRAS = [
        ['/out for delivery|with (the )?(delivery )?courier|on (its|the) way to (you|the recipient)/i', 'Saiu para entrega ao destinatário.'],
        ['/(delivery|attempt).{0,30}(fail|unsuccess|unable)|(fail|unsuccess|unable).{0,30}deliver|undeliver/i', 'Tentativa de entrega sem sucesso.'],
        ['/\bdelivered\b|delivery (is )?complete/i', 'Pacote entregue ao destinatário.'],
        ['/ready (for|to be) (pick ?up|collect)|awaiting (customer )?(pick ?up|collection)|available for pick ?up/i', 'Disponível para retirada.'],
        ['/return(ed|ing)? to (the )?(sender|seller)|return(ed)? to origin|being returned/i', 'Pacote em devolução ao remetente.'],
        ['/\blost\b|\bdamaged\b|\bmissing\b/i', 'Ocorrência com o pacote (extravio ou avaria).'],
        ['/customs/i', 'Em processo de liberação aduaneira.'],
        ['/(picked up|collected|pick ?up completed|collection completed)/i', 'Pacote coletado pela transportadora.'],
        ['/\bsort(ed|ing)\b|sorting (center|facility)/i', 'Pacote em triagem.'],
        ['/arrived (at|in)|reached|received (at|by)|arrival/i', 'Pacote chegou a uma unidade da transportadora.'],
        ['/depart(ed|ure)|left (the )?(origin|facility|hub|station|warehouse)|dispatched/i', 'Pacote saiu da unidade.'],
        ['/in transit|on the way|transferr?ed|being transported/i', 'Pacote em trânsito.'],
        ['/shipped|handed over|posted|drop(ped)?[- ]?off/i', 'Pacote postado/enviado.'],
        ['/(order|shipment|shipping) (information )?(received|created)|label (created|generated)|information received/i', 'Informações de envio recebidas pela transportadora.'],
    ];

    public static function traduzir(string $descricao): string
    {
        $texto = trim(preg_replace('/\s+/', ' ', $descricao) ?? '');

        if ($texto === '') {
            return 'Atualização de rastreamento.';
        }

        if (preg_match(self::JA_PORTUGUES, $texto) === 1) {
            return $texto;
        }

        foreach (self::REGRAS as [$padrao, $traduzido]) {
            if (preg_match($padrao, $texto) === 1) {
                return $traduzido;
            }
        }

        return $texto;
    }
}
