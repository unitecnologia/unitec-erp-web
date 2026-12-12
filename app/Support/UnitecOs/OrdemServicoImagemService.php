<?php

namespace App\Support\UnitecOs;

use App\Models\OrdemServico;
use App\Models\OrdemServicoImagem;
use App\Models\User;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;

final class OrdemServicoImagemService
{
    /**
     * Idempotente: se a mesma foto (mesmo conteúdo) já está na OS — reenvio depois de
     * timeout em que o servidor chegou a gravar — devolve a existente em vez de duplicar.
     *
     * @return array{0: OrdemServicoImagem, 1: bool} [imagem, duplicada]
     */
    public function storeFotoIdempotente(OrdemServico $os, User $user, UploadedFile $file): array
    {
        $lock = Cache::lock('unitecos:os-foto:'.$os->id, 30);
        try {
            $lock->block(10);
        } catch (LockTimeoutException) {
            throw new \DomainException('Outra foto desta OS está sendo gravada. Tente novamente.');
        }

        try {
            $existente = $this->fotoIgual($os, $file);
            if ($existente instanceof OrdemServicoImagem) {
                return [$existente, true];
            }

            return [$this->storeFoto($os, $user, $file), false];
        } finally {
            $lock->release();
        }
    }

    private function fotoIgual(OrdemServico $os, UploadedFile $file): ?OrdemServicoImagem
    {
        $caminho = $file->getRealPath();
        if ($caminho === false || ! is_file($caminho)) {
            return null;
        }
        $tamanho = (int) $file->getSize();
        $hash = sha1_file($caminho);
        $disco = Storage::disk('public');

        $candidatas = $os->imagens()
            ->where('tipo', OrdemServicoImagem::TIPO_FOTO)
            ->where('tamanho', $tamanho)
            ->get();

        foreach ($candidatas as $img) {
            $arquivo = (string) ($img->caminho ?? '');
            if ($arquivo === '' || ! $disco->exists($arquivo)) {
                continue;
            }
            if (sha1((string) $disco->get($arquivo)) === $hash) {
                return $img;
            }
        }

        return null;
    }

    public function storeFoto(OrdemServico $os, User $user, UploadedFile $file): OrdemServicoImagem
    {
        $item = (int) ($os->imagens()->where('tipo', OrdemServicoImagem::TIPO_FOTO)->max('item') ?? 0) + 1;
        $path = $file->store('os-imagens/'.$os->id.'/fotos', 'public');

        return $os->imagens()->create([
            'tipo' => OrdemServicoImagem::TIPO_FOTO,
            'empresa_id' => $os->empresa_id,
            'usuario_id' => $user->id,
            'atendente_id' => $user->vendedor_id ? (int) $user->vendedor_id : $os->atendente_id,
            'item' => $item,
            'caminho' => $path,
            'mime' => $file->getMimeType(),
            'tamanho' => $file->getSize(),
        ]);
    }

    public function storeAssinatura(OrdemServico $os, User $user, UploadedFile $file): OrdemServicoImagem
    {
        $this->replaceAssinatura($os);

        $path = $file->store('os-imagens/'.$os->id.'/assinatura', 'public');

        return $os->imagens()->create([
            'tipo' => OrdemServicoImagem::TIPO_ASSINATURA,
            'empresa_id' => $os->empresa_id,
            'usuario_id' => $user->id,
            'atendente_id' => $user->vendedor_id ? (int) $user->vendedor_id : $os->atendente_id,
            'item' => 1,
            'caminho' => $path,
            'mime' => $file->getMimeType() ?: 'image/png',
            'tamanho' => $file->getSize(),
        ]);
    }

    public function replaceAssinatura(OrdemServico $os): void
    {
        $anteriores = $os->imagens()
            ->where('tipo', OrdemServicoImagem::TIPO_ASSINATURA)
            ->get();

        foreach ($anteriores as $img) {
            $this->deleteFileAndRow($img);
        }
    }

    public function deleteFileAndRow(OrdemServicoImagem $img): void
    {
        if (filled($img->caminho) && Storage::disk('public')->exists((string) $img->caminho)) {
            Storage::disk('public')->delete((string) $img->caminho);
        }
        $img->delete();
    }
}
