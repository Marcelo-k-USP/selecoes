@nomenclatura(['selecao' => $matricula->selecao])

Olá {{ $user->name }},<br />
<br />
Sua cobrança para {{ $objetivo }} está em anexo.<br />
Não deixe de pagá-la.<br />
<br />
@include('emails.rodape')
