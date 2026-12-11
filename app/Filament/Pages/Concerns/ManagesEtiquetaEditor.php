<?php

namespace App\Filament\Pages\Concerns;

use App\Support\Erp\ErpContext;
use App\Support\Erp\Printing\Etiqueta\EtiquetaLayout;
use App\Support\Erp\Printing\Etiqueta\EtiquetaModelo;
use App\Support\Erp\Printing\Etiqueta\EtiquetaModeloCatalogo;
use App\Support\Erp\Printing\Etiqueta\EtiquetaRaster;
use App\Support\Erp\Printing\Etiqueta\EtiquetaSelecao;
use Filament\Notifications\Notification;

trait ManagesEtiquetaEditor
{
    public bool $editorAberto = false;

    public string $editorCodigo = '';

    public string $editorNome = '';

    public string $editorOrigem = EtiquetaModelo::GONDOLA;

    public string $editorCampo = 'descricao';

    public string $editorNovoNome = '';

    public float $editorLargura = 89.0;

    public float $editorAltura = 30.0;

    /** @var array<string, array<string, mixed>> */
    public array $editorCampos = [];

    public string $editorPrevia = '';

    /**
     * @var list<array{codigo: string, nome: string}>
     */
    public array $modelosEtiqueta = [
        ['codigo' => 'gondola', 'nome' => 'Etiqueta de Gôndola (89 × 30 mm)'],
        ['codigo' => 'gondola_50x30', 'nome' => 'Etiqueta de Gôndola (50 × 30 mm)'],
    ];

    private bool $editorAtualizando = false;

    public function carregarModelosEtiqueta(): void
    {
        $this->modelosEtiqueta = EtiquetaModeloCatalogo::listar(ErpContext::currentEmpresaId());
        $codigos = array_column($this->modelosEtiqueta, 'codigo');
        if (! in_array($this->modeloEtiqueta, $codigos, true)) {
            $this->modeloEtiqueta = EtiquetaModelo::GONDOLA;
        }
    }

    public function abrirEditor(): void
    {
        if ($this->previaAberta) {
            $this->fecharPrevia();
        }

        $empresaId = ErpContext::currentEmpresaId();
        $layout = EtiquetaModeloCatalogo::paraImpressao($empresaId, $this->modeloEtiqueta);
        if ($layout === null) {
            Notification::make()
                ->title('Modelo de etiqueta não encontrado.')
                ->warning()
                ->send();

            return;
        }

        $this->aplicarLayoutNoEditor($layout, $this->modeloEtiqueta);
        $this->editorNovoNome = '';
        $this->editorCampo = 'descricao';
        $this->editorAberto = true;
        $this->atualizarPreviaEditor();
    }

    public function fecharEditor(): void
    {
        $this->editorAberto = false;
        $this->editorPrevia = '';
        $this->editorCampos = [];
        $this->editorNovoNome = '';
    }

    public function updatedEditorLargura(): void
    {
        $this->sincronizarPreviaEditor();
    }

    public function updatedEditorAltura(): void
    {
        $this->sincronizarPreviaEditor();
    }

    public function updatedEditorCampos(): void
    {
        $this->sincronizarPreviaEditor();
    }

    public function posicionarCampo(string $campo, float $x, float $y): void
    {
        if (! $this->editorAberto || ! isset($this->editorCampos[$campo]) || ! is_array($this->editorCampos[$campo])) {
            return;
        }

        $this->editorCampo = $campo;
        $this->editorCampos[$campo]['x'] = round(min(max(0, $x), max(0, $this->editorLargura)), 1);
        $this->editorCampos[$campo]['y'] = round(min(max(0, $y), max(0, $this->editorAltura)), 1);
        $this->atualizarPreviaEditor();
    }

    public function dimensionarCampo(string $campo, float $largura, float $altura): void
    {
        if (! $this->editorAberto || ! isset($this->editorCampos[$campo]) || ! is_array($this->editorCampos[$campo])) {
            return;
        }

        $this->editorCampo = $campo;
        $this->editorCampos[$campo]['w'] = round(min(max(2, $largura), max(2, $this->editorLargura)), 1);
        $this->editorCampos[$campo]['h'] = round(min(max(1.5, $altura), max(1.5, $this->editorAltura)), 1);
        $this->atualizarPreviaEditor();
    }

    public function salvarModeloEtiqueta(): void
    {
        $empresaId = $this->empresaDoEditor();
        if ($empresaId === null) {
            return;
        }

        try {
            EtiquetaModeloCatalogo::salvar(
                $empresaId,
                $this->editorCodigo,
                $this->editorNome,
                $this->layoutDoEditor(),
            );
        } catch (\Throwable $e) {
            Notification::make()
                ->title('Modelo de etiqueta')
                ->body($e->getMessage())
                ->danger()
                ->send();

            return;
        }

        $this->carregarModelosEtiqueta();
        $this->aplicarLayoutNoEditor($this->layoutDoEditor(), $this->editorCodigo);
        $this->atualizarPreviaEditor();

        Notification::make()
            ->title('Modelo salvo.')
            ->success()
            ->send();
    }

    public function salvarModeloEtiquetaComoNovo(): void
    {
        $empresaId = $this->empresaDoEditor();
        if ($empresaId === null) {
            return;
        }

        try {
            $criado = EtiquetaModeloCatalogo::salvarComoNovo(
                $empresaId,
                $this->editorNovoNome,
                $this->layoutDoEditor(),
            );
        } catch (\Throwable $e) {
            Notification::make()
                ->title('Modelo de etiqueta')
                ->body($e->getMessage())
                ->danger()
                ->send();

            return;
        }

        $this->modeloEtiqueta = $criado['codigo'];
        $this->editorNome = $criado['nome'];
        $this->editorNovoNome = '';
        $this->aplicarLayoutNoEditor($this->layoutDoEditor(), $criado['codigo']);
        $this->carregarModelosEtiqueta();
        $this->atualizarPreviaEditor();

        Notification::make()
            ->title('Novo modelo salvo.')
            ->success()
            ->send();
    }

    public function restaurarModeloEtiqueta(): void
    {
        $empresaId = $this->empresaDoEditor();
        if ($empresaId === null) {
            return;
        }

        try {
            $layout = EtiquetaModeloCatalogo::restaurar($empresaId, $this->editorCodigo, $this->editorOrigem);
        } catch (\Throwable $e) {
            Notification::make()
                ->title('Modelo de etiqueta')
                ->body($e->getMessage())
                ->danger()
                ->send();

            return;
        }

        $this->aplicarLayoutNoEditor($layout, $this->editorCodigo);
        $this->carregarModelosEtiqueta();
        $this->atualizarPreviaEditor();

        Notification::make()
            ->title('Modelo restaurado para o padrão original.')
            ->success()
            ->send();
    }

    public function atualizarPreviaEditor(): void
    {
        if (! $this->editorAberto || $this->editorAtualizando) {
            return;
        }

        $this->editorAtualizando = true;

        try {
            $png = app(EtiquetaRaster::class)->png($this->itemAmostraEditor(), $this->layoutDoEditor());
            $this->editorPrevia = base64_encode($png);
        } catch (\Throwable $e) {
            $this->editorPrevia = '';
            Notification::make()
                ->title('Pré-visualização do modelo')
                ->body($e->getMessage())
                ->danger()
                ->send();
        } finally {
            $this->editorAtualizando = false;
        }
    }

    private function sincronizarPreviaEditor(): void
    {
        if (! $this->editorAberto || $this->editorAtualizando) {
            return;
        }

        $this->atualizarPreviaEditor();
    }

    /**
     * @param  array<string, mixed>  $layout
     */
    private function aplicarLayoutNoEditor(array $layout, string $codigo): void
    {
        $layout = EtiquetaLayout::normalizar($layout);
        $this->editorCodigo = $codigo;
        $this->editorNome = (string) $layout['rotulo'];
        $this->editorOrigem = (string) $layout['origem'];
        $this->editorLargura = (float) $layout['largura_mm'];
        $this->editorAltura = (float) $layout['altura_mm'];
        $this->editorCampos = $layout['campos'];
    }

    /**
     * @return array<string, mixed>
     */
    private function layoutDoEditor(): array
    {
        return EtiquetaLayout::normalizar([
            'origem' => $this->editorOrigem,
            'rotulo' => $this->editorNome,
            'largura_mm' => $this->editorLargura,
            'altura_mm' => $this->editorAltura,
            'campos' => $this->editorCampos,
        ]);
    }

    /**
     * Usa o primeiro produto marcado. A lista de impressão não é alterada.
     *
     * @return array<string, mixed>
     */
    private function itemAmostraEditor(): array
    {
        foreach ($this->itensImpressao as $item) {
            if (! is_array($item) || ! EtiquetaSelecao::marcado($item)) {
                continue;
            }

            return $item;
        }

        return [
            'codigo' => '1',
            'codigo_barras' => '7891234567895',
            'descricao' => 'PRODUTO EXEMPLO 2L',
            'preco' => '12,90',
            'unidade' => 'UN',
            'validade' => '',
        ];
    }

    private function empresaDoEditor(): ?int
    {
        $empresaId = ErpContext::currentEmpresaId();
        if ($empresaId === null) {
            Notification::make()
                ->title('Empresa não identificada.')
                ->warning()
                ->send();
        }

        return $empresaId;
    }
}
