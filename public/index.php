<!DOCTYPE html>
<html lang="pt-BR">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Cadastro — leitura automática da CNH</title>
<style>
  body { font-family: system-ui, sans-serif; max-width: 860px; margin: 2rem auto; padding: 0 1rem; color: #1d2433; }
  fieldset { border: 1px solid #d5dae3; border-radius: 8px; margin-bottom: 1.25rem; padding: 1rem 1.25rem; }
  legend { font-weight: 600; padding: 0 .4rem; }
  .grade { display: grid; grid-template-columns: repeat(auto-fill, minmax(220px, 1fr)); gap: .8rem 1rem; }
  label { display: flex; flex-direction: column; font-size: .85rem; gap: .25rem; }
  input { padding: .45rem .5rem; border: 1px solid #b9c1cf; border-radius: 6px; font-size: .95rem; }
  input.lido { background: #eef8ee; border-color: #6fb27a; }
  .upload { display: flex; gap: .75rem; align-items: center; flex-wrap: wrap; }
  #status { font-size: .9rem; }
  #avisos { color: #8a5a00; font-size: .85rem; margin: .5rem 0 0; padding-left: 1.2rem; }
  button { padding: .55rem 1rem; border-radius: 6px; border: 0; background: #1f5fbf; color: #fff; font-size: .95rem; cursor: pointer; }
</style>
</head>
<body>
<h1>Cadastro</h1>

<fieldset>
  <legend>Preencher com a CNH</legend>
  <div class="upload">
    <input type="file" id="arquivo-cnh" accept="application/pdf,image/jpeg,image/png,image/webp" capture="environment">
    <span id="status">Envie o PDF da CNH Digital ou uma foto da CNH.</span>
  </div>
  <ul id="avisos"></ul>
</fieldset>

<!-- Os atributos data-cnh ligam cada campo à chave devolvida pela API.
     No seu formulário, basta adicionar data-cnh="..." aos inputs existentes. -->
<form method="post" action="#">
  <fieldset>
    <legend>Dados pessoais</legend>
    <div class="grade">
      <label>Nome completo <input name="nome" data-cnh="nome"></label>
      <label>CPF <input name="cpf" data-cnh="cpf"></label>
      <label>Data de nascimento <input type="date" name="data_nascimento" data-cnh="data_nascimento"></label>
      <label>Naturalidade <input name="local_nascimento" data-cnh="local_nascimento"></label>
      <label>UF nascimento <input name="uf_nascimento" data-cnh="uf_nascimento" maxlength="2"></label>
      <label>RG <input name="rg" data-cnh="rg_numero"></label>
      <label>Órgão emissor <input name="rg_orgao" data-cnh="rg_orgao_emissor"></label>
      <label>UF do RG <input name="rg_uf" data-cnh="rg_uf" maxlength="2"></label>
      <label>Nome do pai <input name="nome_pai" data-cnh="nome_pai"></label>
      <label>Nome da mãe <input name="nome_mae" data-cnh="nome_mae"></label>
    </div>
  </fieldset>
  <fieldset>
    <legend>Habilitação</legend>
    <div class="grade">
      <label>Nº registro CNH <input name="cnh_registro" data-cnh="cnh_numero_registro"></label>
      <label>Categoria <input name="cnh_categoria" data-cnh="cnh_categoria"></label>
      <label>1ª habilitação <input type="date" name="cnh_primeira" data-cnh="cnh_data_primeira_habilitacao"></label>
      <label>Emissão <input type="date" name="cnh_emissao" data-cnh="cnh_data_emissao"></label>
      <label>Validade <input type="date" name="cnh_validade" data-cnh="cnh_data_validade"></label>
      <label>Observações <input name="cnh_obs" data-cnh="cnh_observacoes"></label>
    </div>
  </fieldset>
  <button type="submit">Salvar cadastro</button>
</form>

<script>
document.getElementById('arquivo-cnh').addEventListener('change', async (evento) => {
  const arquivo = evento.target.files[0];
  if (!arquivo) return;

  const status = document.getElementById('status');
  const avisos = document.getElementById('avisos');
  status.textContent = 'Lendo a CNH…';
  avisos.innerHTML = '';

  const corpo = new FormData();
  corpo.append('cnh', arquivo);

  try {
    const resposta = await fetch('api/ler-cnh.php', { method: 'POST', body: corpo });
    const json = await resposta.json();
    if (!json.ok) throw new Error(json.erro);

    let preenchidos = 0;
    document.querySelectorAll('[data-cnh]').forEach((campo) => {
      const valor = json.dados[campo.dataset.cnh];
      if (valor) {
        campo.value = valor;
        campo.classList.add('lido');
        preenchidos++;
      }
    });
    status.textContent = `${preenchidos} campos preenchidos. Confira antes de salvar.`;
    (json.dados.avisos || []).forEach((texto) => {
      const li = document.createElement('li');
      li.textContent = texto;
      avisos.appendChild(li);
    });
  } catch (erro) {
    status.textContent = erro.message || 'Falha ao ler a CNH.';
  }
});
</script>
</body>
</html>
