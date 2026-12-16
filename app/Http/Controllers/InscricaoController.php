<?php

namespace App\Http\Controllers;

use App\Http\Requests\InscricaoRequest;
use App\Jobs\AtualizaStatusSelecoes;
use App\Mail\InscricaoMail;
use App\Models\Arquivo;
use App\Models\Disciplina;
use App\Models\Inscricao;
use App\Models\LinhaPesquisa;
use App\Models\LocalUser;
use App\Models\Nivel;
use App\Models\Selecao;
use App\Models\SolicitacaoIsencaoTaxa;
use App\Models\TipoArquivo;
use App\Models\User;
use App\Services\CobrancaService;
use App\Utils\JSONForms;
use Hash;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

class InscricaoController extends Controller
{
    protected $cobrancaService;

    // crud generico
    public static $data = [
        'title' => 'Inscrições',
        'url' => 'inscricoes',     // caminho da rota do resource
        'modal' => true,
        'showId' => false,
        'viewBtn' => true,
        'editBtn' => false,
        'model' => 'App\Models\Inscricao',
    ];

    public function __construct(CobrancaService $cobrancaService)
    {
        $this->middleware('auth')->except([
            'listaSelecoesParaNovaInscricao',
            'create',
            'store'
        ]);    // exige que o usuário esteja logado, exceto para estes métodos listados
        $this->cobrancaService = $cobrancaService;
    }

    /**
     * Display a listing of the resource.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return \Illuminate\Http\Response
     */
    public function index(Request $request)
    {
        if (in_array(session('perfil'), ['admin', 'gerente', 'docente']))
            Gate::authorize('inscricoes.viewAny');
        else
            Gate::authorize('inscricoes.viewTheir');

        \UspTheme::activeUrl('inscricoes');
        return view('inscricoes.index', $this->monta_compact_index());
    }

    /**
     * Mostra lista de seleções e respectivas categorias
     * para selecionar e criar nova inscrição
     *
     * @param  \Illuminate\Http\Request   $request
     * @return \Illuminate\Http\Response
     */
    public function listaSelecoesParaNovaInscricao(Request $request)
    {
        Gate::authorize('inscricoes.create');

        $request->validate(['filtro' => 'nullable|string']);

        \UspTheme::activeUrl('inscricoes/create');
        AtualizaStatusSelecoes::dispatch()->onConnection('sync');
        $vinculos = Selecao::listarSelecoesParaNovaInscricao();    // obtém as seleções dentro dos vínculos
        return view('inscricoes.listaselecoesparanovainscricao', compact('vinculos'));
    }

    /**
     * Show the form for creating a new resource.
     *
     * @param  \App\Models\Selecao        $selecao
     * @param  ?\App\Models\Nivel         $nivel
     * @return \Illuminate\Http\Response
     */
    public function create(Selecao $selecao, ?Nivel $nivel = null)
    {
        Gate::authorize('inscricoes.create', $selecao);

        $inscricao = new Inscricao;
        $inscricao->selecao = $selecao;
        $user = Auth::user();
        // se o usuário já solicitou isenção de taxa para esta seleção...
        $solicitacaoisencaotaxa = $user->solicitacoesIsencaoTaxa()?->where('selecao_id', $selecao->id)->first();
        if ($solicitacaoisencaotaxa) {
            $solicitacaoisencaotaxa_extras = json_decode($solicitacaoisencaotaxa->extras, true);
            $extras = array(
                'nome' => $user->name,
                'tipo_de_documento' => $solicitacaoisencaotaxa_extras['tipo_de_documento'],
                'numero_do_documento' => $solicitacaoisencaotaxa_extras['numero_do_documento'],
                'cpf' => $solicitacaoisencaotaxa_extras['cpf'],
                'celular' => ((!Str::contains($user->telefone, 'ramal USP')) ? $user->telefone : ''),
                'e_mail' => $user->email,
            );
        } else
            $extras = array(
                'nome' => $user->name,
                'celular' => ((!Str::contains($user->telefone, 'ramal USP')) ? $user->telefone : ''),
                'e_mail' => $user->email,
            );
        if ($selecao->exigeNivel())
            $extras['nivel'] = $nivel->id;
        $inscricao->extras = json_encode($extras);

        \UspTheme::activeUrl('inscricoes/create');
        return view('inscricoes.edit', $this->monta_compact($inscricao, 'create'));
    }

    /**
     * Store a newly created resource in storage.
     *
     * @param  \Illuminate\Http\Request        $request
     * @return \Illuminate\Http\Response
     */
    public function store(Request $request)
    {
        $selecao = Selecao::find($request->selecao_id);
        Gate::authorize('inscricoes.create', $selecao);

        // garante que a forma de pagamento foi informada quando deve haver cobrança
        if ($selecao->tem_taxa && !SolicitacaoIsencaoTaxa::aprovada($request->input('extras.cpf'), $selecao) && empty($request->input('extras.forma_pagamento'))) {
            $request->session()->flash('alert-danger', 'A forma de pagamento da taxa é obrigatória');
            return back()->withInput();
        }

        $user = Auth::user();

        // transaction para não ter problema de inconsistência do DB
        $inscricao = DB::transaction(function () use ($request, $user, $selecao) {

            // grava a inscrição
            $inscricao = new Inscricao;
            $inscricao->selecao_id = $selecao->id;
            $inscricao->estado = 'Aguardando Envio';
            $inscricao->extras = json_encode($request->extras);
            $inscricao->saveQuietly();      // vamos salvar sem evento pois o autor ainda não está cadastrado
            $inscricao->load('selecao');    // com isso, $inscricao->selecao é carregado
            $inscricao->users()->attach($user, ['papel' => 'Autor']);

            return $inscricao;
        });

        // agora sim vamos disparar o evento (necessário porque acima salvamos com saveQuietly)
        event('eloquent.created: App\Models\Inscricao', $inscricao);

        $inscricao->agendarTarefa();

        $request->session()->flash('alert-success', 'Envie os documentos necessários para a avaliação da sua inscrição<br />' .
            'Sem eles, sua inscrição não será avaliada!');
        \UspTheme::activeUrl('inscricoes/create');
        return redirect()->to(url('inscricoes/edit/' . $inscricao->id))->with($this->monta_compact($inscricao, 'edit', 'arquivos'));    // se fosse return view, um eventual F5 do usuário duplicaria o registro... POSTs devem ser com redirect
    }

    /**
     * Display the specified resource.
     *
     * @param  \Illuminate\Http\Request   $request
     * @param  \App\Models\Inscricao      $inscricao
     * @return \Illuminate\Http\Response
     */
    public function edit(Request $request, Inscricao $inscricao)
    {
        Gate::authorize('inscricoes.view', $inscricao);    // este 1o passo da edição é somente um show, não chega a haver um update

        \UspTheme::activeUrl('inscricoes');
        $inscricao->selecao->atualizarStatus();
        return view('inscricoes.edit', $this->monta_compact($inscricao, 'edit', session('scroll')));    // repassa scroll que eventualmente veio de redirect()->to(url(
    }

    /**
     * Update the specified resource in storage.
     *
     * @param  \Illuminate\Http\Request   $request
     * @param  \App\Models\Inscricao      $inscricao
     * @return \Illuminate\Http\Response
     */
    public function update(Request $request, Inscricao $inscricao)
    {
        if (($inscricao->estado === 'Aprovada') && ($request->conjunto_alterado != 'estado')) {
            $request->session()->flash('alert-danger', 'Não é permitido editar inscrição que já tenha sido aprovada');
            \UspTheme::activeUrl('inscricoes');
            return view('inscricoes.edit', $this->monta_compact($inscricao, 'edit'));
        }

        if ($request->input('acao', null) == 'envio') {
            Gate::authorize('inscricoes.update', $inscricao);

            $extras = json_decode(stripslashes($inscricao->extras), true);
            if ($inscricao->todosArquivosRequeridosPresentes($extras['nivel'] ?? null)) {

                $disciplinas_id = (isset($extras['disciplinas']) ? $extras['disciplinas'] : []);
                if (!$inscricao->selecao->exigeDisciplinas() || (count($disciplinas_id) > 0)) {

                    // verifica se ultrapassou o máximo de disciplinas para aluno especial
                    $cpf = $extras['cpf'];
                    $qtde_disciplinas_inscricoes_anteriores = Inscricao::where('extras->cpf', $cpf)->where('selecao_id', $inscricao->selecao->id)->where('estado', 'Enviada')->sum(DB::raw('JSON_LENGTH(extras->"$.disciplinas")'));
                    if (!$inscricao->selecao->exigeDisciplinas() ||
                        (count($disciplinas_id) + $qtde_disciplinas_inscricoes_anteriores <= ($inscricao->selecao->categoria->max_disciplinas ?: PHP_INT_MAX))) {
                        $inscricao->estado = 'Enviada';
                        $inscricao->save();

                        $info_adicional = '';
                        $user = Auth::user();
                        if ($inscricao->selecao->tem_taxa && !SolicitacaoIsencaoTaxa::aprovada($cpf, $inscricao->selecao))
                            if (($inscricao->selecao->vinculo->cobranca_momento_envio == 'Envio da Inscrição/Matrícula') && $inscricao->cobrancaFoiGerada)
                                $info_adicional = (!$inscricao->selecao->exigeDisciplinas() ? ' e sua cobrança foi enviada, não deixe de pagá-la' : ((count($disciplinas_id) == 1) ? ' e sua cobrança foi enviada, não deixe de pagá-la' : ' e suas cobranças foram enviadas, não deixe de pagá-las'));

                        $request->session()->flash('alert-success', 'Sua inscrição foi enviada' . $info_adicional);
                        \UspTheme::activeUrl('inscricoes');
                        return redirect()->to(url('inscricoes'))->with($this->monta_compact_index());    // se fosse return view, um eventual F5 do usuário duplicaria o registro... POSTs devem ser com redirect
                    } else {
                        $request->session()->flash('alert-danger', 'Você pode se inscrever em no máximo ' . $inscricao->selecao->categoria->max_disciplinas . ' disciplina(s) como aluno especial');
                        \UspTheme::activeUrl('inscricoes');
                        return view('inscricoes.edit', $this->monta_compact($inscricao, 'edit', 'disciplinas'));
                    }
                } else {
                    $request->session()->flash('alert-danger', 'É necessário antes escolher a(s) disciplina(s)');
                    \UspTheme::activeUrl('inscricoes');
                    return view('inscricoes.edit', $this->monta_compact($inscricao, 'edit', 'disciplinas'));
                }
            } else {
                $request->session()->flash('alert-danger', 'É necessário antes enviar todos os documentos exigidos');
                \UspTheme::activeUrl('inscricoes');
                return view('inscricoes.edit', $this->monta_compact($inscricao, 'edit', 'arquivos'));
            }
        }

        if ($request->conjunto_alterado == 'estado') {
            Gate::authorize('inscricoes.updateStatus', $inscricao);

            $inscricao->estado = $request->estado;
            $inscricao->save();

            $request->session()->flash('alert-success', 'Estado da inscrição alterado com sucesso');

        } else {
            Gate::authorize('inscricoes.update', $inscricao);

            // garante que a forma de pagamento foi informada quando deve haver cobrança
            if ($inscricao->selecao->tem_taxa && !SolicitacaoIsencaoTaxa::aprovada($request->input('extras.cpf'), $inscricao->selecao) && empty($request->input('extras.forma_pagamento'))) {
                $request->session()->flash('alert-danger', 'A forma de pagamento da taxa é obrigatória');
                return back()->withInput();
            }

            $extras = json_decode($inscricao->extras, true);
            if (isset($extras['disciplinas']))
                $request->merge(['extras' => array_merge($request->input('extras', []), ['disciplinas' => $extras['disciplinas']])]);    // pelo fato de vir do card-principal, $request->extras não vem com as disciplinas... então precisamos recuperá-las a partir de $extras
            $inscricao->extras = json_encode($request->input('extras'));
            $inscricao->save();

            $request->session()->flash('alert-success', 'Inscrição alterada com sucesso');
        }

        \UspTheme::activeUrl('inscricoes');
        return view('inscricoes.edit', $this->monta_compact($inscricao, 'edit'));
    }

    /**
     * Adiciona uma disciplina relacionada à inscrição
     * autorizado a qualquer um que tenha acesso à inscrição
     */
    public function storeDisciplina(Request $request, Inscricao $inscricao)
    {
        Gate::authorize('inscricoes.update', $inscricao);

        $request->validate([
            'id' => 'required',
        ],
        [
            'id.required' => 'Disciplina obrigatória',
        ]);

        // transaction para não ter problema de inconsistência do DB
        $db_transaction = DB::transaction(function () use ($request, $inscricao) {

            $info_adicional = '';
            $disciplina = Disciplina::where('id', $request->id)->first();

            $extras = json_decode($inscricao->extras, true);
            $disciplinas_id = (isset($extras['disciplinas']) ? $extras['disciplinas'] : []);
            $existia = is_array($disciplinas_id) && in_array($request->id, $disciplinas_id);

            if (!$existia) {
                $extras['disciplinas'][] = $request->id;
                $inscricao->extras = json_encode($extras);

                if ($inscricao->selecao->vinculo->cobranca_momento_envio == 'Envio da Inscrição/Matrícula')
                    // se já havia enviado a inscrição, avisa para reenviá-la
                    if ($inscricao->estado == 'Enviada') {
                        $inscricao->estado = 'Aguardando Envio';
                        $info_adicional = '<br />Reenvie esta inscrição para gerar ' . ((count($extras['disciplinas']) == 1) ? 'nova cobrança' : 'novas cobranças');
                    }

                $inscricao->save();
            }

            return ['disciplina' => $disciplina, 'existia' => $existia, 'info_adicional' => $info_adicional];
        });

        if (!$db_transaction['existia'])
            $request->session()->flash('alert-success', 'A disciplina ' . $db_transaction['disciplina']->sigla . ' - ' . $db_transaction['disciplina']->nome . ' foi adicionada a esta inscrição' . $db_transaction['info_adicional']);
        else
            $request->session()->flash('alert-info', 'A disciplina ' . $db_transaction['disciplina']->sigla . ' - ' . $db_transaction['disciplina']->nome . ' já estava vinculada a esta inscrição');
        \UspTheme::activeUrl('inscricoes');
        return redirect()->to(url('inscricoes/edit/' . $inscricao->id))->with($this->monta_compact($inscricao, 'edit', 'disciplinas'));    // se fosse return view, um eventual F5 do usuário duplicaria o registro... POSTs devem ser com redirect
    }

    /**
     * Remove uma disciplina relacionada à inscrição
     */
    public function destroyDisciplina(Request $request, Inscricao $inscricao, Disciplina $disciplina)
    {
        Gate::authorize('inscricoes.update', $inscricao);

        $info_adicional = '';

        $extras = json_decode($inscricao->extras, true);
        $disciplinas_id = (isset($extras['disciplinas']) ? $extras['disciplinas'] : []);
        $indice = array_search($disciplina->id, $disciplinas_id);

        if ($indice !== false) {
            unset($extras['disciplinas'][$indice]);
            $inscricao->extras = json_encode($extras);

            if ($inscricao->selecao->vinculo->cobranca_momento_envio == 'Envio da Inscrição/Matrícula')
                // se já havia enviado a inscrição, avisa para reenviá-la
                if ($inscricao->estado == 'Enviada') {
                    $inscricao->estado = 'Aguardando Envio';
                    $info_adicional = '<br />Reenvie esta inscrição para gerar ' . ((count($extras['disciplinas']) == 1) ? 'nova cobrança' : 'novas cobranças');
                }

            $inscricao->save();
        }

        $request->session()->flash('alert-success', 'A disciplina ' . $disciplina->sigla . ' - '. $disciplina->nome . ' foi removida dessa inscrição' . $info_adicional);
        \UspTheme::activeUrl('inscricoes');
        return redirect()->to(url('inscricoes/edit/' . $inscricao->id))->with($this->monta_compact($inscricao, 'edit', 'disciplinas'));    // se fosse return view, um eventual F5 do usuário duplicaria o registro... POSTs devem ser com redirect
    }

    /**
     * Gera a(s) cobrança(s) para a inscrição - usado por admins para gerar manualmente a(s) cobrança(s), caso necessário
     */
    public function geraCobrancas(Request $request, Inscricao $inscricao)
    {
        $forma_pagamento = $request->forma_pagamento;
        if (!$inscricao->selecao->exigeDisciplinas()) {
            // gera a cobrança da inscrição
            if (empty($this->cobrancaService->gerarCobranca($inscricao, 'Inscricao', null, $forma_pagamento)['nome_original'])) {
                $request->session()->flash('alert-danger', 'Não foi possível gerar a cobrança para essa inscrição.');
                \UspTheme::activeUrl('inscricoes');
                return redirect()->to(url('inscricoes/edit/' . $inscricao->id))->with($this->monta_compact($inscricao, 'edit'));    // se fosse return view, um eventual F5 do usuário duplicaria o registro... POSTs devem ser com redirect
            }
        } else
            // gera uma cobrança para cada disciplina solicitada
            foreach ($request->disciplinas as $sigla => $valor)
                if (empty($this->cobrancaService->gerarCobranca($inscricao, 'Inscricao', $sigla, $forma_pagamento)['nome_original'])) {
                    $request->session()->flash('alert-danger', 'Não foi possível gerar a cobrança da disciplina ' . $sigla . ' para essa inscrição<br />' .
                        'A geração da(s) cobrança(s) foi abortada');
                    \UspTheme::activeUrl('inscricoes');
                    return redirect()->to(url('inscricoes/edit/' . $inscricao->id))->with($this->monta_compact($inscricao, 'edit'));
                }

        $request->session()->flash('alert-success', (!$inscricao->selecao->exigeDisciplinas() ? 'A cobrança foi gerada com sucesso' : 'A(s) cobrança(s) foi(ram) gerada(s) com sucesso'));
        \UspTheme::activeUrl('inscricoes');
        return redirect()->to(url('inscricoes/edit/' . $inscricao->id))->with($this->monta_compact($inscricao, 'edit', 'arquivos'));
    }

    /**
     * Envia uma cobrança da inscrição - usado por admins para enviar manualmente a cobrança, caso necessário
     */
    public function enviaCobranca(Request $request, Inscricao $inscricao, Arquivo $arquivo)
    {
        if (!$arquivo || !$arquivo->inscricoes->contains($inscricao)) {
            $request->session()->flash('alert-danger', 'Esse documento não existe ou não pertence a essa inscrição');
            \UspTheme::activeUrl('inscricoes');
            return redirect()->to(url('inscricoes/edit/' . $inscricao->id))->with($this->monta_compact($inscricao, 'edit'));
        }

        // envia e-mail para o candidato com a cobrança
        // envio do e-mail "15" do README.md
        $passo = 'cobrança - envio manual';
        $user = $inscricao->pessoas('Autor');
        $arquivo->conteudo = base64_encode(Storage::get($arquivo->caminho));
        \Mail::to($user->email)
            ->queue(new InscricaoMail(compact('passo', 'inscricao', 'user', 'arquivo')));

        $request->session()->flash('alert-success', 'A cobrança foi enviada com sucesso');
        \UspTheme::activeUrl('inscricoes');
        return redirect()->to(url('inscricoes/edit/' . $inscricao->id))->with($this->monta_compact($inscricao, 'edit', 'arquivos'));
    }

    public function monta_compact_index()
    {
        $data = self::$data;
        $objetos = Inscricao::listarInscricoes();
        foreach ($objetos as $objeto) {
            $extras = json_decode($objeto->extras, true);
            if ($objeto->selecao->exigeLinhaPesquisa())
                $objeto->linha_pesquisa = (isset($extras['linha_pesquisa']) ? (LinhaPesquisa::where('id', $extras['linha_pesquisa'])->first()->nome ?? null) : null);
            else
                $objeto->linha_pesquisa = null;
            $objeto->disciplinas = (isset($extras['disciplinas']) ? (Disciplina::whereIn('id', $extras['disciplinas'])->orderBy('sigla')->get()->map(function ($disciplina) {
                return $disciplina->sigla . ' - ' . $disciplina->nome;
            })->implode(',<br />')) : null);
        }
        $classe_nome = 'Inscricao';
        $max_upload_size = config('selecoes.upload_max_filesize');
        $niveis = Nivel::all();

        return compact('data', 'objetos', 'classe_nome', 'max_upload_size', 'niveis');
    }

    public function monta_compact(Inscricao $inscricao, string $modo, ?string $scroll = null)
    {
        $data = (object) self::$data;
        $inscricao->selecao->template_inscricoes = JSONForms::orderTemplate($inscricao->selecao->template_inscricoes);
        $objeto = $inscricao;
        $classe_nome = 'Inscricao';
        $classe_nome_plural = 'inscricoes';
        $form = JSONForms::generateForm($objeto->selecao, $classe_nome, $objeto);
        $extras = json_decode($objeto->extras, true);
        $objeto_disciplinas = ((isset($extras['disciplinas']) && is_array($extras['disciplinas'])) ? Disciplina::whereIn('id', $extras['disciplinas'])->orderBy('sigla')->get() : collect());
        $disciplinas = Disciplina::obterDisciplinasPossiveis($objeto->selecao);
        $nivel = (isset($extras['nivel']) ? Nivel::where('id', $extras['nivel'])->first()->nome : '');
        $objeto->tiposarquivo = TipoArquivo::obterTiposArquivoDaSelecao('Inscricao', ($objeto->selecao->exigeNivel() ? collect([['nome' => $nivel]]) : collect()), $objeto->selecao)
            ->filter(function ($tipoarquivo) use ($inscricao) { return (!str_starts_with($tipoarquivo->nome, 'Boleto Bancário') && !str_starts_with($tipoarquivo->nome, 'Pix')) || $inscricao->selecao->tem_taxa; })
            ->sortBy(function ($tipoarquivo) { return (str_starts_with($tipoarquivo->nome, 'Boleto Bancário') || str_starts_with($tipoarquivo->nome, 'Pix')) ? '1_' . $tipoarquivo->nome : '0_'; });
        $tiposarquivo_selecao = TipoArquivo::obterTiposArquivoPossiveis('Selecao', null, $objeto->selecao)
            ->filter(function ($tipoarquivo) use ($inscricao) { return ($tipoarquivo->nome !== 'Normas para Isenção de Taxa') || $inscricao->selecao->tem_taxa; });
        $solicitacaoisencaotaxa_aprovada = SolicitacaoIsencaoTaxa::aprovada($extras['cpf'] ?? null, $objeto->selecao);
        $cobranca_momento_envio = $inscricao->selecao->vinculo->cobranca_momento_envio;
        foreach ($inscricao->arquivos as $arquivo)
            $arquivo->situacao = (($arquivo->pivot->tipo === 'Boleto Bancário' || $arquivo->pivot->tipo === 'Pix') ? Str::lower($this->cobrancaService->situacaoCobranca($arquivo->id) ?? '') : null);
        $max_upload_size = config('selecoes.upload_max_filesize');

        return compact('data', 'objeto', 'classe_nome', 'classe_nome_plural', 'form', 'modo', 'objeto_disciplinas', 'disciplinas', 'nivel', 'tiposarquivo_selecao', 'solicitacaoisencaotaxa_aprovada', 'cobranca_momento_envio', 'max_upload_size', 'scroll');
    }
}
