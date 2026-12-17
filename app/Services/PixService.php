<?php

namespace App\Services;

use App\Models\Arquivo;
use App\Models\TipoArquivo;
use App\Utils\ClasseUtils;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\Carbon;
use Exception;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Uspdev\Pix;

class PixService
{
    public function gerarPix(object $objeto, string $classe_nome, ?string $disciplina_sigla = null)
    {
        $extras = json_decode($objeto->extras, true);
        $cpf = str_replace(['-', '.'], '', $extras['cpf']);    // a lei 14.534/2023 estabeleceu que estrangeiros devem possuir CPF para cursar pós-graduação

        $pix = new Pix(config('selecoes.ws_pix_usuario'), config('selecoes.ws_pix_senha'));
        $data = array(
            'tipoPessoa' => 'PF',
            'docPesOrg' => $cpf,
            'nomPesOrg' => $extras['nome'],
            'valor' => $objeto->selecao->cobranca_valor,
            'infoCobranca' => ($objeto->selecao->exigeDisciplinas() ?
                ($objeto->selecao->fazInscricoes() ? 'Inscrição' : 'Matrícula') . ' para Aluno Especial - Disciplina ' . $disciplina_sigla :
                (!$objeto->selecao->exigePrograma() || $objeto->selecao->fazInscricoes() ? 'Inscrição para o Processo Seletivo ' . $objeto->selecao->nome : 'Matrícula para o Programa ' . $objeto->selecao->programa?->nomeCompleto())),
            'emailPesOrg' => $extras['e_mail'],
            'codigoFonteRecurso' => $objeto->selecao->vinculo->cobranca_codigo_fonte_recurso,
            'codigoUnidadeDespesa' => config('replicado.codundclg'),
            'estruturaHierarquica' => $objeto->selecao->vinculo->cobranca_estrutura_hierarquica,
        );

        try {
            config('app.debug') && Log::info('Gerando pix para o CPF ' . $extras['cpf'] . '...');

            $gerar = $pix->gerar($data);
            if ($gerar['status']) {
                $id = $gerar['value']['idfpix'];
                $qrCode = $gerar['value']['qrCode'];
                $qrCodeImgBase64 = $gerar['value']['qrCodeImgBase64'];

                // loga situação da geração do pix
                config('app.debug') && Log::info('$pix->situacao(' . $id . '): ' . json_encode($pix->situacao($id)));

                // marca que a cobrança foi gerada
                $objeto->cobrancaFoiGerada = true;

                // grava o pix como um dos arquivos da inscrição/matrícula, para o candidato poder acessar no site
                $arquivo_caminho = './arquivos/' . $objeto->created_at->year . '/' . uniqid() . Str::random(27) . '.pdf';
                $html = $this->montaPdfDoPix($objeto, $data['infoCobranca'], $qrCode, $qrCodeImgBase64);
                $arquivo_conteudo = Pdf::loadHTML($html)->output();
                Storage::put($arquivo_caminho, $arquivo_conteudo);

                // grava informações do arquivo no banco de dados
                $arquivo = new Arquivo;
                $arquivo->user_id = Auth::user()->id;
                $arquivo->nome_original = ClasseUtils::obterClasseNomeAbreviada($classe_nome) . $objeto->id . '_Pix_' . (is_null($disciplina_sigla) ? '' : strtoupper($disciplina_sigla) . '_') . formatarDataHoraAtualComMilissegundos() . '.pdf';
                $arquivo->caminho = $arquivo_caminho;
                $arquivo->mimeType = 'application/pdf';
                $arquivo->tipoarquivo_id = TipoArquivo::where('classe_nome', ClasseUtils::obterClasseNomePluralAcentuado($classe_nome))->where('nome', 'Pix')->first()->id;
                $arquivo->extras = json_encode(['pix' => ['id' => $id]]);
                $arquivo->save();
                $arquivo->{ ClasseUtils::obterClasseNomePlural($classe_nome) }()->attach($objeto->id, [
                    'tipo' => 'Pix',
                    'disciplina' => $disciplina_sigla
                ]);

                // retorna o conteúdo do PDF
                return ['nome_original' => $arquivo->nome_original, 'conteudo' => base64_encode($arquivo_conteudo)];
            } else {
                Log::info('Erro ao gerar pix... $gerar[\'value\']: ' . $gerar['value']);
                return ['nome_original' => '', 'conteudo' => ''];
            }

        } catch (Exception $e) {
            Log::info('Erro ao gerar pix... $e->getMessage(): ' . $e->getMessage());
            return ['nome_original' => '', 'conteudo' => ''];
        }
    }

    public function situacaoPix(int $arquivo_id)
    {
        $arquivo = Arquivo::find($arquivo_id);
        $arquivo_extras = json_decode($arquivo?->extras, true);
        $codigoIDPix = $arquivo_extras['pix']['id'] ?? null;
        if (is_null($codigoIDPix))
            return '';

        $pix = new Pix(config('selecoes.ws_pix_usuario'), config('selecoes.ws_pix_senha'));

        try {
            config('app.debug') && Log::info('Obtendo situação do pix ' . $codigoIDPix . '...');

            $situacao = $pix->situacao($codigoIDPix, config('selecoes.ws_pix_situacao_timeout'));
            if ($situacao['status'])
                return $situacao['value']['situacao'];
            else {
                Log::info('Erro ao obter situação do pix... $situacao[\'value\']: ' . $situacao['value']);
                return '';
            }

        } catch (Exception $e) {
            Log::info('Erro ao obter situação do pix... $e->getMessage(): ' . $e->getMessage());
            return '';
        }
    }

    private function montaPdfDoPix(object $objeto, string $infoCobranca, string $qrCode, string $qrCodeImgBase64): string
    {
        $extras = json_decode($objeto->extras, true);
        $html = '<!DOCTYPE html>' . PHP_EOL .
                '<html lang="pt-BR">' . PHP_EOL .
                  '<head>' . PHP_EOL .
                    '<meta charset="UTF-8">' . PHP_EOL .
                    '<style>' . PHP_EOL .
                      'body { font-family: DejaVu Sans, sans-serif; font-size: 11px; color: #222; margin: 20px; }' . PHP_EOL .
                      'table { width: 100%; border-collapse: collapse; table-layout: fixed; margin-bottom: 14px; }' . PHP_EOL .
                      'td { border: 1px solid #999; padding: 6px 8px; vertical-align: top; word-wrap: break-word; }' . PHP_EOL .
                      '.header-box { background-color: #f2f4f7; }' . PHP_EOL .
                      '.titulo { font-size: 15px; font-weight: bold; margin: 0 0 4px 0; }' . PHP_EOL .
                      '.subtitulo { font-size: 10px; color: #444; margin: 0; }' . PHP_EOL .
                      '.label { width: 28%; font-weight: bold; background-color: #f8f9fa; color: #333; }' . PHP_EOL .
                      '.valor-destaque { font-size: 14px; font-weight: bold; color: #000; }' . PHP_EOL .
                      '.pix-box { border: 1px solid #999; padding: 14px; text-align: center; }' . PHP_EOL .
                      '.copia-cola { background-color: #f4f4f4; border: 1px dashed #888; padding: 10px; font-family: DejaVu Sans Mono, monospace; font-size: 9.5px; text-align: left; word-break: break-all; overflow-wrap: break-word; }' . PHP_EOL .
                      '.instrucoes { font-size: 10px; color: #555; margin-top: 12px; text-align: left; }' . PHP_EOL .
                    '</style>' . PHP_EOL .
                  '</head>' . PHP_EOL .
                  '<body>' . PHP_EOL .
                    '<table>' . PHP_EOL .
                      '<tr>' . PHP_EOL .
                        '<td class="header-box">' . PHP_EOL .
                          '<p class="titulo">Guia de Pagamento via Pix</p>' . PHP_EOL .
                          '<p class="subtitulo"><strong>Beneficiário:</strong> Universidade de São Paulo (CNPJ: 63.025.530/0001-04)</p>' . PHP_EOL .
                        '</td>' . PHP_EOL .
                      '</tr>' . PHP_EOL .
                    '</table>' . PHP_EOL .
                    '<table>' . PHP_EOL .
                      '<tr>' . PHP_EOL .
                        '<td class="label">Informações ao Pagador</td>' . PHP_EOL .
                        '<td><strong>' . e($infoCobranca) . '</strong></td>' . PHP_EOL .
                      '</tr>' . PHP_EOL .
                      ($objeto->selecao->exigePrograma() && $objeto->selecao->programa ?
                      '<tr>' . PHP_EOL .
                        '<td class="label">Programa</td>' . PHP_EOL .
                        '<td>' . e($objeto->selecao->programa->nomeCompleto()) . '</td>' . PHP_EOL .
                      '</tr>' . PHP_EOL : '') .
                      '<tr>' . PHP_EOL .
                        '<td class="label">Pagador</td>' . PHP_EOL .
                        '<td>' . e($extras['nome']) . ' (CPF: ' . e($extras['cpf']) . ')</td>' . PHP_EOL .
                      '</tr>' . PHP_EOL .
                      '<tr>' . PHP_EOL .
                        '<td class="label">Data de Emissão</td>' . PHP_EOL .
                        '<td>' . now()->format('d/m/Y H:i') . '</td>' . PHP_EOL .
                      '</tr>' . PHP_EOL .
                      '<tr>' . PHP_EOL .
                        '<td class="label">Válido até</td>' . PHP_EOL .
                        '<td>' . now()->addSeconds(86400)->format('d/m/Y H:i') . '</td>' . PHP_EOL .
                      '</tr>' . PHP_EOL .
                      '<tr>' . PHP_EOL .
                        '<td class="label">Valor Cobrado</td>' . PHP_EOL .
                        '<td class="valor-destaque">R$ ' . number_format((float) $objeto->selecao->cobranca_valor, 2, ',', '.') . '</td>' . PHP_EOL .
                      '</tr>' . PHP_EOL .
                    '</table>' . PHP_EOL .
                    '<div class="pix-box">' . PHP_EOL .
                      '<p style="margin: 0 0 8px 0; font-weight: bold;">Escaneie o QR Code no aplicativo do seu banco:</p>' . PHP_EOL .
                      '<img src="' . (str_starts_with($qrCodeImgBase64, 'data:image') ? $qrCodeImgBase64 : 'data:image/png;base64,' . $qrCodeImgBase64) . '" style="width: 180px; height: 180px;" />' . PHP_EOL .
                      '<p style="margin: 12px 0 6px 0; font-weight: bold;">Ou utilize o Pix Copia e Cola:</p>' . PHP_EOL .
                      '<div class="copia-cola">' . e($qrCode) . '</div>' . PHP_EOL .
                      '<div class="instrucoes">' . PHP_EOL .
                        '<strong>Instruções:</strong>' . PHP_EOL .
                        '<ul style="margin: 4px 0 0 16px; padding: 0;">' . PHP_EOL .
                          '<li>Abra o aplicativo do seu banco, acesse a área <strong>Pix</strong> e escolha pagar via <strong>QR Code</strong> ou <strong>Pix Copia e Cola</strong>.</li>' . PHP_EOL .
                          '<li>Antes de confirmar, verifique se o recebedor exibido é <strong>Universidade de São Paulo</strong>.</li>' . PHP_EOL .
                          '<li>Não realize o pagamento após a data/hora de validade do código.</li>' . PHP_EOL .
                        '</ul>' . PHP_EOL .
                      '</div>' . PHP_EOL .
                    '</div>' . PHP_EOL .
                  '</body>' . PHP_EOL .
                '</html>';
        return $html;
    }
}
