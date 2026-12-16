$(document).ready(function() {

  $('[data-toggle="tooltip"]').tooltip();

  $('input[id^="input_arquivo_"]').change(function() {

    let arquivos_validos = true;
    let tamanho_total = 0;
    $.each($(this).prop('files'), (index, file) => {
      if (file.type !== "application/pdf" && !file.name.toLowerCase().endsWith('.pdf')) {
        window.alert("Apenas arquivos PDF são permitidos.");
        $(this).val('');
        arquivos_validos = false;
        return false;    // interrompe o loop $.each
      }
      if (file.size > max_upload_size * 1024) {
        window.alert("O arquivo " + file.name + " excede o tamanho máximo permitido de " + max_upload_size + " Kb.");
        $(this).val('');
        arquivos_validos = false;
        return false;    // interrompe o loop $.each
      }
      tamanho_total += file.size;
    });
    if (!arquivos_validos)
      return false;    // aborta a função inteira, impedindo a execução do submete_form abaixo
    if (tamanho_total > max_upload_size * 1024) {
      window.alert("O tamanho total dos arquivos excede o tamanho máximo permitido de " + max_upload_size + " Kb.");
      $(this).val('');
      return false;    // aborta a função inteira, impedindo a execução do submete_form abaixo
    }

    var i_tipoarquivo = $(this).attr('id').split('_')[2];
    submete_form('arquivos', 'post', i_tipoarquivo);
  });
});

$(document).on('click', '#btn-fechar-modal-processando', function () {
  $('#modal_processando').modal('hide');
  $('#modal-processando-footer').html('').hide();
  $('#processando-mensagem').html('Processando... Aguarde.');
});

function baixar_todos_arquivos(url_zip, url_download, too_many_files = false) {
  $('#modal_processando').modal('show');

  // inicia geração do zip
  $('#processando-mensagem').html('Gerando o arquivo zip... Aguarde.' + (too_many_files ? '<br />Dependendo da quantidade de documentos, este processo pode demorar.' : ''));
  $.ajax({
    url: url_zip,
    method: 'GET',
    success: function(data) {
      if (data.status === 'concluído') {

        // inicia o download do zip usando um link oculto
        $('#processando-mensagem').html('Baixando o arquivo zip... Aguarde.' + (too_many_files ? '<br />Dependendo da quantidade de documentos, este processo pode demorar.' : ''));

        let a = $('<a>', { href: url_download + '?zip_name=' + data.zip_name, style: 'display:none' });
        a.appendTo('body');
        a[0].click();
        a.remove();

        setTimeout(function() {
          $('#modal_processando').modal('hide');    // infelizmente, temos que fechar o download já agora, não dá pra fechar ao término do download pois não há como detectar quando o download termina
        }, 2000);    // espera 2 segundos após o download iniciar para fechar o modal, para dar tempo de ler a mensagem "Baixando o arquivo zip... Aguarde."
      } else {
        $('#processando-mensagem').html(data.mensagem);
        $('#modal-processando-footer').html('<button type="button" class="btn btn-secondary modal-dismiss" id="btn-fechar-modal-processando">Fechar</button>').show();
      }
    },
    error: function() {
      $('#processando-mensagem').html('Ocorreu um erro ao iniciar a geração do arquivo.<br />Por favor, tente novamente.');
      $('#modal-processando-footer').html('<button type="button" class="btn btn-secondary modal-dismiss" id="btn-fechar-modal-processando">Fechar</button>').show();
    }
  });
}

function excluir_arquivo(arquivo_id, arquivo_nome) {
  if (confirm('Tem certeza que deseja deletar o documento ' + arquivo_nome + '?'))
    submete_form('arquivos/' + arquivo_id, 'delete');
}

function gerar_cobrancas(objeto_id, forma_pagamento) {
  submete_form(classe_nome_plural + '/geracobrancas/' + objeto_id, 'post', null, { forma_pagamento: forma_pagamento });
}

function enviar_cobranca(objeto_id, arquivo_id) {
  submete_form(classe_nome_plural + '/' + objeto_id + '/enviacobranca/' + arquivo_id, 'post');
}

function submete_form(acao, metodo, i_tipoarquivo, campos) {
  $('#tipoarquivo').val($('#tipoarquivo_' + i_tipoarquivo).val());
  $('#modal_processando').modal('show');
  $('#form_arquivos').attr({ action: acao });
  $('#form_arquivos .campo-dinamico').remove();    // limpa rastros de submissões anteriores
  $('<input>').attr({ type: 'hidden', name: '_method', value: metodo, class: 'campo-dinamico' }).appendTo('#form_arquivos');    // altera o método do formulário
  if (campos)
    $.each(campos, function(nome, valor) {
      $('<input>').attr({ type: 'hidden', name: nome, value: valor, class: 'campo-dinamico' }).appendTo('#form_arquivos');    // cria campos ocultos (até o momento, apenas o campo forma_pagamento é enviado no parâmetro "campos" deste método)
    });
  $('#form_arquivos').submit();
}
