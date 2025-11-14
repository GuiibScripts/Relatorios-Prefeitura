<?php
// Inclui o autoload do Composer para ler PDF
require 'vendor/autoload.php';

// ==========================================================
// 1. DEFINIÇÕES DE LEITURA DO ARQUIVO TXT
// ==========================================================
define('TXT_MATRICULA_INICIO', 0);
define('TXT_MATRICULA_LEN', 10);
define('TXT_NOME_INICIO', 10);
define('TXT_NOME_LEN', 50);
define('TXT_CPF_INICIO', 60);
define('TXT_CPF_LEN', 11);
define('TXT_VALOR_INICIO', 85);
define('TXT_VALOR_LEN', 13);

// ==========================================================
// 2. INICIALIZAÇÃO DAS VARIÁVEIS
// ==========================================================
$lista_pdf = []; // [cpf => ['nome' => ..., 'valor' => ..., 'matricula' => ...]]
$lista_txt = []; // [cpf => ['nome' => ..., 'valor' => ..., 'arquivos' => [], 'matricula' => ...]]
$matricula_map_txt = []; // [matricula => cpf]
$matricula_map_pdf = []; // [matricula => cpf]
$relatorio_diferencas = [];
$relatorio_nao_descontados = [];
$relatorio_descontados_indevidamente = [];
$relatorio_erros_digitacao = [];
$total_pdf = 0.0;
$total_txt = 0.0;
$total_diferenca = 0.0;

// ==========================================================
// INÍCIO DO PROCESSAMENTO PHP (mesma lógica de antes)
// ==========================================================
if ($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_FILES['arquivos_pdf']) && isset($_FILES['arquivos_txt'])) {

    // 3. PROCESSAR ARQUIVOS TXT
    foreach ($_FILES['arquivos_txt']['tmp_name'] as $index => $caminhoArquivo) {
        if ($_FILES['arquivos_txt']['error'][$index] !== UPLOAD_ERR_OK) continue;
        $nomeArquivoTXT = $_FILES['arquivos_txt']['name'][$index];
        $lines = file($caminhoArquivo);
        
        foreach ($lines as $line) {
            $line_utf8 = iconv('ISO-8859-1', 'UTF-8//IGNORE', $line);
            if (strlen(trim($line_utf8)) < TXT_VALOR_INICIO + TXT_VALOR_LEN) continue;

            $matricula_raw = trim(substr($line_utf8, TXT_MATRICULA_INICIO, TXT_MATRICULA_LEN));
            $matricula_sem_zeros = ltrim($matricula_raw, '0');
            $matricula_formatada = '0.00';
            
            if (strlen($matricula_sem_zeros) > 2) {
                $parte_principal = substr($matricula_sem_zeros, 0, -2);
                $parte_digito = substr($matricula_sem_zeros, -2);
                $matricula_formatada = $parte_principal . '.' . $parte_digito;
            } elseif (strlen($matricula_sem_zeros) == 2) {
                $matricula_formatada = '0.' . $matricula_sem_zeros;
            } elseif (strlen($matricula_sem_zeros) == 1) {
                $matricula_formatada = '0.0' . $matricula_sem_zeros;
            }
            
            $nome = trim(substr($line_utf8, TXT_NOME_INICIO, TXT_NOME_LEN));
            $cpf = trim(substr($line_utf8, TXT_CPF_INICIO, TXT_CPF_LEN));
            $valorStr = trim(substr($line_utf8, TXT_VALOR_INICIO, TXT_VALOR_LEN));
            $valor = (float)$valorStr; 
            $cpf_formatado = preg_replace('/(\d{3})(\d{3})(\d{3})(\d{2})/', '$1.$2.$3-$4', $cpf);

            if (!empty($cpf_formatado) && strlen($cpf_formatado) === 14 && $valor > 0) {
                if (!isset($lista_txt[$cpf_formatado])) {
                    $lista_txt[$cpf_formatado] = [
                        'nome' => $nome, 
                        'valor' => $valor,
                        'arquivos' => [$nomeArquivoTXT],
                        'matricula' => $matricula_formatada
                    ];
                } else {
                    $lista_txt[$cpf_formatado]['valor'] += $valor;
                    if (!in_array($nomeArquivoTXT, $lista_txt[$cpf_formatado]['arquivos'])) {
                        $lista_txt[$cpf_formatado]['arquivos'][] = $nomeArquivoTXT;
                    }
                }
                $total_txt += $valor;
                $matricula_map_txt[$matricula_formatada] = $cpf_formatado;
            }
        }
    }

    // 4. PROCESSAR ARQUIVOS PDF
    $parser = new \Smalot\PdfParser\Parser();
    
    foreach ($_FILES['arquivos_pdf']['tmp_name'] as $index => $caminhoArquivo) {
        if ($_FILES['arquivos_pdf']['error'][$index] !== UPLOAD_ERR_OK) continue;
        try {
            $pdf = $parser->parseFile($caminhoArquivo);
            $texto = $pdf->getText();
            $regex = "/^(\d+\.\d{1,2})([\p{L}\s\.]+?)\s+(\d{3}\.\d{3}\.\d{3}-\d{2})\s+([\d\.,]+)\d{2}\/\d{2}\/\d{4}/mu";
            
            if (preg_match_all($regex, $texto, $matches, PREG_SET_ORDER)) {
                foreach ($matches as $match) {
                    $matricula_raw = $match[1];
                    $nome = trim($match[2]);
                    $cpf = trim($match[3]);
                    $valorOriginal = trim($match[4]);
                    $partes_pdf = explode('.', $matricula_raw);
                    $matricula_formatada = sprintf('%s.%02d', $partes_pdf[0], (int)$partes_pdf[1]);
                    $valorLimpo = str_replace('.', '', $valorOriginal); 
                    $valor = (float)str_replace(',', '.', $valorLimpo);
                    
                    if (!isset($lista_pdf[$cpf])) {
                        $lista_pdf[$cpf] = [
                            'nome' => $nome, 
                            'valor' => $valor,
                            'matricula' => $matricula_formatada
                        ];
                    } else {
                        $lista_pdf[$cpf]['valor'] += $valor;
                    }
                    $total_pdf += $valor;
                    $matricula_map_pdf[$matricula_formatada] = $cpf;
                }
            }
        } catch (Exception $e) { /* ignora erro de pdf */ }
    }

    // 5. COMPARAR AS DUAS LISTAS
    $todos_cpfs = array_keys($lista_txt + $lista_pdf);
    
    foreach ($todos_cpfs as $cpf) {
        $em_txt = isset($lista_txt[$cpf]);
        $em_pdf = isset($lista_pdf[$cpf]);
        
        if ($em_txt && $em_pdf) {
            $valor_txt = $lista_txt[$cpf]['valor'];
            $valor_pdf = $lista_pdf[$cpf]['valor'];
            
            if (abs($valor_txt - $valor_pdf) > 0.01) {
                $relatorio_diferencas[$cpf] = [
                    'nome' => $lista_txt[$cpf]['nome'],
                    'valor_txt' => $valor_txt,
                    'valor_pdf' => $valor_pdf,
                    'diferenca' => $valor_pdf - $valor_txt,
                    'arquivos_txt' => $lista_txt[$cpf]['arquivos']
                ];
            }
        } elseif ($em_txt && !$em_pdf) {
            $relatorio_nao_descontados[$cpf] = [
                'nome' => $lista_txt[$cpf]['nome'],
                'valor_txt' => $lista_txt[$cpf]['valor'],
                'arquivos_txt' => $lista_txt[$cpf]['arquivos'],
                'matricula' => $lista_txt[$cpf]['matricula']
            ];
        } elseif (!$em_txt && $em_pdf) {
            $relatorio_descontados_indevidamente[$cpf] = [
                'nome' => $lista_pdf[$cpf]['nome'],
                'valor_pdf' => $lista_pdf[$cpf]['valor'],
                'matricula' => $lista_pdf[$cpf]['matricula']
            ];
        }
    }
    
    // 6. VERIFICAÇÃO CRUZADA
    foreach ($relatorio_descontados_indevidamente as $cpf_pdf => $data_pdf) {
        $matricula_pdf = $data_pdf['matricula'];
        if (isset($matricula_map_txt[$matricula_pdf])) {
            $cpf_txt = $matricula_map_txt[$matricula_pdf];
            if (isset($relatorio_nao_descontados[$cpf_txt])) {
                $data_txt = $relatorio_nao_descontados[$cpf_txt];
                $relatorio_erros_digitacao[] = [
                    'cpf_txt' => $cpf_txt,
                    'nome_txt' => $data_txt['nome'],
                    'cpf_pdf_correto' => $cpf_pdf,
                    'arquivos_txt' => $data_txt['arquivos_txt']
                ];
                unset($relatorio_nao_descontados[$cpf_txt]);
                unset($relatorio_descontados_indevidamente[$cpf_pdf]);
            }
        }
    }
    
    $total_diferenca = $total_pdf - $total_txt;
}
// ==========================================================
// FIM DO PROCESSAMENTO PHP
// ==========================================================
?>

<!DOCTYPE html>
<html lang="pt-br">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Sistema Comparativo SSPMO</title>
    <style>
        body { font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, "Helvetica Neue", Arial, sans-serif; margin: 20px; background-color: #f4f7f6; }
        .container { max-width: 1280px; margin: auto; background: #fff; padding: 25px 30px; border-radius: 10px; box-shadow: 0 4px 12px rgba(0,0,0,0.05); }
        form { margin-bottom: 20px; }
        table { width: 100%; border-collapse: collapse; margin-top: 0; }
        th, td { padding: 12px 15px; border: 1px solid #ddd; text-align: left; }
        th { background-color: #f4f7f6; color: #333; text-transform: uppercase; font-size: 0.85em; letter-spacing: 0.5px; }
        h1 { color: #222; font-size: 1.8em; margin-bottom: 30px; text-align: center; }
        h2 { color: #333; border-bottom: 2px solid #004a91; padding-bottom: 10px; margin-top: 30px; }
        .upload-container { display: grid; grid-template-columns: 1fr 1fr; gap: 20px; margin-bottom: 25px; }
        .upload-section { background-color: #fdfdfd; border: 1px solid #ddd; padding: 20px; border-radius: 8px; }
        .upload-section label { font-weight: 600; color: #333; display: block; margin-bottom: 12px; font-size: 1.1em; }
        input[type="file"] { display: block; font-size: 0.95em; color: #555; background: #fff; border: 1px solid #ccc; border-radius: 5px; padding: 8px 10px; width: 100%; }
        button[type="submit"] { background-color: #004a91; color: white; font-size: 1.1em; font-weight: 600; padding: 15px 20px; border: none; border-radius: 8px; cursor: pointer; width: 100%; transition: background-color 0.2s; }
        button[type="submit"]:hover { background-color: #003a73; }
        .resumo-container { display: grid; grid-template-columns: repeat(3, 1fr); gap: 20px; margin-top: 25px; }
        .resumo-box { background-color: #f9f9f9; border: 1px solid #ddd; border-radius: 8px; padding: 20px; text-align: center; }
        .resumo-box p { margin: 0; font-size: 1em; color: #555; font-weight: 500; }
        .resumo-box .valor { font-size: 1.7em; font-weight: 700; color: #333; margin-top: 5px; display: block;}
        .resumo-box .valor.positivo { color: #28a745; }
        .resumo-box .valor.negativo { color: #dc3545; }
        .accordion-header { background-color: #4b5563; color: white; cursor: pointer; padding: 15px 20px; width: 100%; border: none; text-align: left; outline: none; font-size: 1.1em; transition: 0.4s; margin-top: 10px; border-radius: 8px; display: flex; justify-content: space-between; font-weight: 600; }
        .accordion-header.erros-digitacao { background-color: #17a2b8; }
        .accordion-header:hover, .accordion-header.active { background-color: #374151; }
        .accordion-header.erros-digitacao:hover, .accordion-header.erros-digitacao.active { background-color: #138496; }
        .accordion-header span { font-weight: 500; background-color: rgba(255,255,255,0.9); color: #333; padding: 4px 10px; border-radius: 15px; font-size: 0.9em; }
        .accordion-content { padding: 0; background-color: white; max-height: 0; overflow: hidden; transition: max-height 0.3s ease-out; border: 1px solid #ddd; border-top: none; border-radius: 0 0 8px 8px; }
        .col-origem { font-size: 0.9em; color: #555; word-break: keep-all; white-space: nowrap; }
        .col-correcao { font-size: 0.95em; color: #dc3545; font-weight: 600; }
        .col-status { font-weight: 600; color: #b08100; }
        .action-buttons { display: grid; grid-template-columns: 1fr 1fr; gap: 20px; margin-bottom: 25px; }
        .btn-primary, .btn-secondary { display: block; text-decoration: none; font-size: 1.1em; font-weight: 600; padding: 15px 20px; border: none; border-radius: 8px; cursor: pointer; text-align: center; transition: background-color 0.2s; }
        .btn-primary { background-color: #004a91; color: white; }
        .btn-primary:hover { background-color: #003a73; }
        .btn-secondary { background-color: #6c757d; color: white; }
        .btn-secondary:hover { background-color: #5a6268; }
    </style>
</head>
<body>

    <div class="container">
        <h1>Sistema Comparativo SSPMO</h1>

        <?php if ($_SERVER['REQUEST_METHOD'] != 'POST'): ?>
            <form action="index.php" method="POST" enctype="multipart/form-data">
                <div class="upload-container">
                    <div class="upload-section">
                        <label for="arquivos_pdf">Selecione os PDFs (Separados por Plano)</label>
                        <input type="file" name="arquivos_pdf[]" id="arquivos_pdf" accept=".pdf" required multiple>
                    </div>
                    <div class="upload-section">
                        <label for="arquivos_txt">Selecione os TXTs (Separados por Plano)</label>
                        <input type="file" name="arquivos_txt[]" id="arquivos_txt" accept=".txt" required multiple>
                    </div>
                </div>
                <button type="submit">Comparar!</button>
            </form>
        
        <?php else: // SE FOI ENVIADO, MOSTRA OS BOTÕES DE AÇÃO E OS RESULTADOS ?>
        
            <div class="action-buttons">
                <a href="index.php" class="btn-primary">Fazer nova Comparação</a>
                <button type="button" id="imprimirBtn" class="btn-secondary">Imprimir Relatório</button>
            </div>

            <div id="relatorioParaImprimir">
                <h2>Resumo Financeiro</h2>
                <div class="resumo-container">
                    <div class="resumo-box">
                        <p>Total Enviado (TXT)</p>
                        <span class="valor" id="resumo-txt-valor"><?php echo "R$ " . number_format($total_txt, 2, ',', '.'); ?></span>
                    </div>
                    <div class="resumo-box">
                        <p>Total Descontado (PDF)</p>
                        <span class="valor" id="resumo-pdf-valor"><?php echo "R$ " . number_format($total_pdf, 2, ',', '.'); ?></span>
                    </div>
                    <div class="resumo-box">
                        <p>Diferença (PDF - TXT)</p>
                        <span class="valor <?php echo $total_diferenca >= 0 ? 'positivo' : 'negativo'; ?>" id="resumo-dif-valor">
                            <?php echo "R$ " . number_format($total_diferenca, 2, ',', '.'); ?>
                        </span>
                    </div>
                </div>

                <h2>Relatório de Divergências</h2>

                <button class="accordion-header erros-digitacao">
                    <strong>Erros de Digitação</strong>
                    <span><?php echo count($relatorio_erros_digitacao); ?> registros</span>
                </button>
                <div class="accordion-content" id="content-erros">
                    <?php if (empty($relatorio_erros_digitacao)): ?>
                        <p style="padding: 15px;">Nenhum registro encontrado.</p>
                    <?php else: ?>
                        <table>
                            <thead>
                                <tr>
                                    <th>CPF (do TXT)</th>
                                    <th>Nome (do TXT)</th>
                                    <th>Correção Sugerida</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($relatorio_erros_digitacao as $item): ?>
                                    <tr>
                                        <td><?php echo htmlspecialchars($item['cpf_txt']); ?></td>
                                        <td><?php echo htmlspecialchars($item['nome_txt']); ?></td>
                                        <td class="col-correcao">
                                            Altere o CPF <?php echo htmlspecialchars($item['cpf_txt']); ?> 
                                            para <?php echo htmlspecialchars($item['cpf_pdf_correto']); ?> 
                                            no Relatório <?php echo htmlspecialchars(implode(', ', $item['arquivos_txt'])); ?>.
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    <?php endif; ?>
                </div>

                <button class="accordion-header">
                    <strong>Divergência de Valores</strong>
                    <span><?php echo count($relatorio_diferencas); ?> registros</span>
                </button>
                <div class="accordion-content" id="content-divergencia">
                    <?php if (empty($relatorio_diferencas)): ?>
                        <p style="padding: 15px;">Nenhum registro encontrado.</p>
                    <?php else: ?>
                        <table>
                            <thead>
                                <tr>
                                    <th>CPF</th>
                                    <th>Nome</th>
                                    <th>Origem (TXT)</th>
                                    <th>Enviado (TXT)</th>
                                    <th>Descontado (PDF)</th>
                                    <th>Diferença</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($relatorio_diferencas as $cpf => $item): ?>
                                    <tr>
                                        <td><?php echo htmlspecialchars($cpf); ?></td>
                                        <td><?php echo htmlspecialchars($item['nome']); ?></td>
                                        <td class="col-origem"><?php echo htmlspecialchars(implode(', ', $item['arquivos_txt'])); ?></td>
                                        <td><?php echo "R$ " . number_format($item['valor_txt'], 2, ',', '.'); ?></td>
                                        <td><?php echo "R$ " . number_format($item['valor_pdf'], 2, ',', '.'); ?></td>
                                        <td>
                                            <?php 
                                            $dif_valor = $item['diferenca'];
                                            $dif_texto = "R$ " . number_format(abs($dif_valor), 2, ',', '.');
                                            echo $dif_valor > 0 ? "$dif_texto (a mais)" : "$dif_texto (a menos)";
                                            ?>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    <?php endif; ?>
                </div>

                <button class="accordion-header">
                    <strong>Não Descontados</strong>
                    <span><?php echo count($relatorio_nao_descontados); ?> registros</span>
                </button>
                <div class="accordion-content" id="content-nao-descontados">
                    <?php if (empty($relatorio_nao_descontados)): ?>
                        <p style="padding: 15px;">Nenhum registro encontrado.</p>
                    <?php else: ?>
                        <table>
                            <thead>
                                <tr>
                                    <th>CPF</th>
                                    <th>Nome</th>
                                    <th>Valor Enviado (TXT)</th>
                                    <th>Origem (TXT)</th>
                                    <th>Status</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($relatorio_nao_descontados as $cpf => $item): ?>
                                    <tr>
                                        <td><?php echo htmlspecialchars($cpf); ?></td>
                                        <td><?php echo htmlspecialchars($item['nome']); ?></td>
                                        <td><?php echo "R$ " . number_format($item['valor_txt'], 2, ',', '.'); ?></td>
                                        <td class="col-origem"><?php echo htmlspecialchars(implode(', ', $item['arquivos_txt'])); ?></td>
                                        <td class="col-status">Desconto não efetuado</td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    <?php endif; ?>
                </div>

                <button class="accordion-header">
                    <strong>Descontado Indevidamente</strong>
                    <span><?php echo count($relatorio_descontados_indevidamente); ?> registros</span>
                </button>
                <div class="accordion-content" id="content-indevidos">
                    <?php if (empty($relatorio_descontados_indevidamente)): ?>
                        <p style="padding: 15px;">Nenhum registro encontrado.</p>
                    <?php else: ?>
                        <table>
                            <thead>
                                <tr>
                                    <th>CPF</th>
                                    <th>Nome</th>
                                    <th>Valor Descontado (PDF)</th>
                                    <th>Status</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($relatorio_descontados_indevidamente as $cpf => $item): ?>
                                    <tr>
                                        <td><?php echo htmlspecialchars($cpf); ?></td>
                                        <td><?php echo htmlspecialchars($item['nome']); ?></td>
                                        <td><?php echo "R$ " . number_format($item['valor_pdf'], 2, ',', '.'); ?></td>
                                        <td style="color: #dc3545; font-weight: 600;">Desconto indevido</td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    <?php endif; ?>
                </div>
            </div> <?php endif; ?>

    </div> <script>
        // Script do Accordion (só é necessário se a página foi processada)
        <?php if ($_SERVER['REQUEST_METHOD'] == 'POST'): ?>
        var acc = document.getElementsByClassName("accordion-header");
        for (var i = 0; i < acc.length; i++) {
            acc[i].addEventListener("click", function() {
                // Fecha todos os outros
                for (var j = 0; j < acc.length; j++) {
                    if (this !== acc[j]) {
                        acc[j].classList.remove("active");
                        acc[j].nextElementSibling.style.maxHeight = null;
                    }
                }
                
                // Abre/Fecha o atual
                this.classList.toggle("active");
                var panel = this.nextElementSibling;
                if (panel.style.maxHeight) {
                    panel.style.maxHeight = null;
                } else {
                    panel.style.maxHeight = panel.scrollHeight + "px";
                }
            });
        }
        <?php endif; ?>
    </script>

    <?php // ================================================== ?>
    <?php // SCRIPT DE IMPRESSÃO REESCRITO
    if ($_SERVER['REQUEST_METHOD'] == 'POST'): ?>
    <?php // ================================================== ?>
    <script>
        document.getElementById('imprimirBtn').addEventListener('click', function() {
            
            // 1. Pega os valores do resumo
            var valTxt = document.getElementById('resumo-txt-valor').innerText;
            var valPdf = document.getElementById('resumo-pdf-valor').innerText;
            var valDif = document.getElementById('resumo-dif-valor').innerText;

            // 2. Pega o HTML de cada tabela de resultados
            var tableErros = document.getElementById('content-erros').innerHTML;
            var tableDivergencia = document.getElementById('content-divergencia').innerHTML;
            var tableNaoDescontados = document.getElementById('content-nao-descontados').innerHTML;
            var tableIndevidos = document.getElementById('content-indevidos').innerHTML;

            // 3. Define os estilos de impressão (SIMPLES, SEM QUEBRA DE PÁGINA)
            var estilos = `
                body { 
                    font-family: Arial, sans-serif; 
                    margin: 25px; 
                }
                table { 
                    width: 100%; 
                    border-collapse: collapse; 
                    margin-top: 10px; 
                    margin-bottom: 25px; /* Espaço após cada tabela */
                    font-size: 0.9em;
                }
                th, td { 
                    padding: 8px; 
                    border: 1px solid #ccc; 
                    text-align: left; 
                }
                th { 
                    background-color: #f4f4f4; 
                    color: #000;
                    font-weight: bold;
                }
                h1 { font-size: 1.5em; text-align: center; margin-bottom: 20px; }
                h2 { font-size: 1.2em; margin-top: 30px; border-bottom: 1px solid #999; padding-bottom: 5px; }
                h3 { font-size: 1.1em; margin-top: 20px; margin-bottom: 5px; }
                
                /* Estilos do relatório original */
                .col-origem { font-size: 0.9em; color: #333; }
                .col-correcao { font-size: 0.95em; color: #dc3545; font-weight: 600; }
                .col-status { font-weight: 600; color: #b08100; }
                p { padding: 15px; background-color: #f9f9f9; border: 1px solid #eee; }
            `;
            
            // 4. Abre a nova aba e escreve o HTML simplificado
            var win = window.open('', '_blank');
            win.document.write('<html><head><title>Relatório de Conferência Detalhado</title>');
            win.document.write('<style>' + estilos + '</style>');
            win.document.write('</head><body>');
            
            // CONSTRÓI O RELATÓRIO SIMPLIFICADO
            win.document.write('<h1>Relatório de Conferência Detalhado</h1>');
            
            // Resumo
            win.document.write('<h2>Resumo Financeiro</h2>');
            win.document.write('<p><strong>Valor Enviado TXTs:</strong> ' + valTxt + '</p>');
            win.document.write('<p><strong>Valor Descontado PDFs:</strong> ' + valPdf + '</p>');
            win.document.write('<p><strong>Diferença:</strong> ' + valDif + '</p>');

            // Relatório Detalhado
            win.document.write('<h2>Relatório Detalhado</h2>');
            
            win.document.write('<h3>Erros de Digitação</h3>');
            win.document.write(tableErros);
            
            win.document.write('<h3>Divergência de Valores</h3>');
            win.document.write(tableDivergencia);
            
            win.document.write('<h3>Não Descontados</h3>');
            win.document.write(tableNaoDescontados);
            
            win.document.write('<h3>Descontado Indevidamente</h3>');
            win.document.write(tableIndevidos);

            win.document.write('</body></html>');
            win.document.close();
            
            // 5. Espera o conteúdo carregar e chama a impressão
            setTimeout(() => {
                win.focus();
                win.print();
            }, 500);
        });
    </script>
    <?php endif; ?>

</body>
</html>
