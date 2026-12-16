@nomenclatura(['selecao' => $matricula->selecao])

Olá {{ $user->name }},<br />
<br />
Você reenviou sua matrícula para {{ $objetivo }}.<br />
@if (($cobranca_momento_envio == 'Envio da Inscrição/Matrícula') && ($arquivos_count > 0))
  Pelo fato de você ter incluído e/ou removido disciplinas, o sistema gerou nova(s) cobrança(s) para pagamento.<br />
  Não deixe de pagar {{ ($arquivos_count == 1) ? 'a cobrança que segue' : 'as cobranças que seguem' }} em anexo.<br />
@endif
<br />
@foreach ($arquivos_erro as $arquivo_erro)
  {!! $arquivo_erro !!}<br />
@endforeach
@include('emails.rodape')
