<?php

/**
 * Adminer SQL Ollama Plugin
 *
 * AI prompt in SQL command generating queries with Ollama
 * Uses local Ollama API: /api/generate
 *
 * Autocomplete in the Ollama textarea reuses Adminer's CodeMirror dictionary:
 * - SQL keywords
 * - table names
 * - column names already loaded by Adminer
 *
 * Developer: Guilherme Saldanha
 * Website: https://guisaldanha.com/
 *
 * Distribution: Free, keeping developer credit.
 *
 * @link https://ollama.com/
 * @link https://www.adminer.org/plugins/#use
 * @link https://guisaldanha.com/
 */


class AdminerSqlOllama extends Adminer\Plugin {

    private $host;
    private $model;

    /**
     * @param string $host  Ollama host (default: http://localhost:11434)
     * @param string $model Ollama model (default: qwen2.5-coder:3b)
     */
    function __construct($host = "http://localhost:11434", $model = "qwen2.5-coder:3b") {
        $this->host = rtrim($host, '/');
        $this->model = $model;
    }

    function headers() {
        if (isset($_POST["ollama"]) && !isset($_POST["query"])) {

            // Build prompt with DB structure (compact format)
            $prompt = "Database schema (" . Adminer\get_driver(Adminer\DRIVER) . "):\n";
            foreach (Adminer\tables_list() as $table => $type) {
                $fields = Adminer\fields($table);
                $prompt .= $table . ":";
                $first = true;
                foreach ($fields as $field) {
                    if (!$first) {
                        $prompt .= ",";
                    }
                    $prompt .= $field["field"] . "(" . $field["type"] . ")";
                    if ($field["primary"]) {
                        $prompt .= "*";
                    }
                    $first = false;
                }
                $prompt .= "\n";
            }

            $prompt .= "\nGenerate SQL query for:\n";
            $prompt .= $_POST["ollama"] . "\n\n";
            $prompt .= "Return only SQL.\n";

            // print_r($prompt);

            $data = json_encode(array(
                "model" => $this->model,
                "system" => "You are an expert SQL generator. Always return only valid SQL queries. Never explain. For SELECT queries, always include a LIMIT clause at the end (default 100) unless explicitly instructed otherwise. Do not include LIMIT in INSERT, UPDATE, or DELETE unless explicitly requested.",
                "prompt" => $prompt,
                "stream" => false,
                "temperature" => 0.2,
            ));

            $context = stream_context_create(array(
                "http" => array(
                    "method" => "POST",
                    "header" => array(
                        "User-Agent: AdminerSqlOllama/" . Adminer\VERSION,
                        "Content-Type: application/json"
                    ),
                    "content" => $data,
                    "ignore_errors" => true,
                    "timeout" => 300
                )
            ));

            $response = json_decode(
                file_get_contents($this->host . "/api/generate", false, $context)
            );

            if (!$response || !isset($response->response)) {
                echo "-- Error communicating with Ollama";
            } else {
                $text = $response->response;
                $text2 = preg_replace(
                    '~(\n|^)```sql\n(.+)\n```(\n|$)~sU',
                    "*/\n\n\\2\n\n/*",
                    "/*\n$text\n*/",
                    -1,
                    $count
                );
                echo ($count
                    ? preg_replace('~/\*\s*\*/\n*~', '', $text2)
                    : $text
                );
            }

            exit;
        }
    }

    function sqlPrintAfter() {

        echo "<p><textarea name='ollama' class='sqlarea' rows='5' cols='50' placeholder='Ask Ollama' autocomplete='off' spellcheck='false'>" .
            Adminer\h($_POST["ollama"]) .
            "</textarea>\n";

        ?>

<p><input type='button' value='Ollama'>

<style <?php echo Adminer\nonce(); ?>>
#ollama-ac {
    position: absolute;
    background: #fff;
    border: 1px solid #c8c8c8;
    border-radius: 3px;
    box-shadow: 2px 3px 8px rgba(0,0,0,.18);
    z-index: 9999;
    max-height: 180px;
    overflow-y: auto;
    min-width: 160px;
    font-family: monospace;
    font-size: 13px;
}
#ollama-ac .oa-item {
    padding: 3px 10px;
    cursor: pointer;
    white-space: nowrap;
}
#ollama-ac .oa-item:hover,
#ollama-ac .oa-item.oa-active {
    background: #3277CB;
    color: #fff;
}
#ollama-ac .oa-item.oa-active .oa-kw,
#ollama-ac .oa-item.oa-active .oa-tbl,
#ollama-ac .oa-item.oa-active .oa-col,
#ollama-ac .oa-item:hover .oa-kw,
#ollama-ac .oa-item:hover .oa-tbl,
#ollama-ac .oa-item:hover .oa-col {
    color: inherit;
}
#ollama-ac .oa-kw  { color: #07c; }
#ollama-ac .oa-tbl { color: #905; }
#ollama-ac .oa-col { color: #690; }
#ollama-ac .oa-item.oa-active .oa-kw,
#ollama-ac .oa-item.oa-active .oa-tbl,
#ollama-ac .oa-item.oa-active .oa-col { color: inherit; }
</style>

<script <?php echo Adminer\nonce(); ?>>
(function () {

    const ollamaText   = qsl('textarea');
    const ollamaButton = qsl('input');

    // ── Reutiliza o dicionário já carregado pelo CodeMirror ───────────────
    // CodeMirror.hint.sql armazena keywords em CodeMirror.resolveMode('text/x-sql').keywords
    // e tabelas/colunas são passadas via options.tables na instância da sqlarea.
    // Buscamos esses dados de forma não-intrusiva, sem recriar nada.

    // ── Coleta dicionário de palavras ────────────────────────────────────
    // Estratégia 1: intercepta jush.autocompleteSql antes do Adminer chamá-lo.
    //   O Adminer 5 faz: autocompleter = jush.autocompleteSql(escape, tablesObj)
    //   onde tablesObj = {"tabela": ["col1","col2"], ...}
    // Estratégia 2 (fallback): lê window.autocompleter._tables depois do DOMContentLoaded.
    // Estratégia 3 (fallback): extrai do DOM — o Adminer renderiza links de tabela no menu.

    let _capturedTables = null;

    (function interceptJush() {
        function tryHook() {
            if (typeof jush !== 'undefined' && typeof jush.autocompleteSql === 'function') {
                const _orig = jush.autocompleteSql;
                jush.autocompleteSql = function(escape, tables) {
                    if (tables && typeof tables === 'object') {
                        _capturedTables = tables;
                    }
                    return _orig.call(this, escape, tables);
                };
                return;
            }
            setTimeout(tryHook, 30);
        }
        tryHook();
    })();

    function extractTablesFromAutocompleter() {
        // Após o DOMContentLoaded, window.autocompleter já existe.
        // Tenta extrair o objeto tables de suas propriedades internas.
        if (!window.autocompleter) return null;
        const ac = window.autocompleter;
        // Tenta propriedades conhecidas
        for (const prop of ['_tables', 'tables', '_words', 'words', '_data', 'data']) {
            if (ac[prop] && typeof ac[prop] === 'object') return ac[prop];
        }
        // Percorre todas as propriedades procurando um objeto {string: array}
        for (const prop of Object.keys(ac)) {
            const val = ac[prop];
            if (val && typeof val === 'object' && !Array.isArray(val)) {
                const keys = Object.keys(val);
                if (keys.length > 0 && Array.isArray(val[keys[0]])) return val;
            }
        }
        return null;
    }

    function extractTablesFromDOM() {
        // Fallback: o Adminer renderiza os nomes das tabelas no menu lateral (#tables)
        const tables = {};
        document.querySelectorAll('#tables a[href*="table="], #tables a[href*="select="]').forEach(a => {
            const m = a.href.match(/[?&](?:table|select)=([^&]+)/);
            if (m) tables[decodeURIComponent(m[1])] = [];
        });
        return Object.keys(tables).length ? tables : null;
    }

    function buildWordList() {
        const words = { kw: new Set(), tbl: new Set(), col: new Set() };

        // 1. Tabelas/colunas — tenta as três estratégias em ordem
        const tablesObj = _capturedTables
                       || extractTablesFromAutocompleter()
                       || extractTablesFromDOM()
                       || {};

        Object.keys(tablesObj).forEach(t => {
            words.tbl.add(t);
            const cols = tablesObj[t];
            if (Array.isArray(cols))
                cols.forEach(c => { if (c) words.col.add(c); });
            else if (cols && typeof cols === 'object')
                Object.keys(cols).forEach(c => { if (c) words.col.add(c); });
        });

        // 2. Keywords SQL — lê do CodeMirror se disponível, senão usa lista embutida
        let gotKw = false;
        try {
            if (typeof CodeMirror !== 'undefined') {
                ['text/x-sql','text/x-mysql','text/x-pgsql','text/x-sqlite'].forEach(m => {
                    try {
                        const mode = CodeMirror.resolveMode(m);
                        if (mode && mode.keywords) {
                            Object.keys(mode.keywords).forEach(k => words.kw.add(k.toUpperCase()));
                            gotKw = true;
                        }
                    } catch(e) {}
                });
            }
        } catch(e) {}

        if (!gotKw) {
            // Lista abrangente de keywords SQL (múltiplos dialetos)
            ('ABS ADD AFTER ALL ALTER ANALYZE AND AS ASC ATTACH AUTOINCREMENT AVG ' +
             'BEGIN BETWEEN BY CASE CAST CHECK COLLATE COLUMN COMMIT CONSTRAINT COUNT ' +
             'CREATE CROSS CURRENT_DATE CURRENT_TIME CURRENT_TIMESTAMP DATABASE DEFAULT ' +
             'DEFERRABLE DEFERRED DELETE DESC DETACH DISTINCT DROP EACH ELSE END ESCAPE ' +
             'EXCEPT EXCLUSIVE EXISTS EXPLAIN FAIL FILTER FIRST FOLLOWING FOR FOREIGN FROM ' +
             'FULL GLOB GROUP GROUPS HAVING IF IGNORE IMMEDIATE IN INDEX INDEXED INITIALLY ' +
             'INNER INSERT INSTEAD INTERSECT INTO IS ISNULL JOIN KEY LAST LEFT LIKE LIMIT ' +
             'MATCH MAX MIN MOD NATURAL NO NOT NOTHING NOTNULL NULL NULLS OF OFFSET ON OR ' +
             'ORDER OTHERS OUTER OVER PARTITION PLAN PRAGMA PRECEDING PRIMARY QUERY RAISE ' +
             'RANGE RECURSIVE REFERENCES REGEXP REINDEX RELEASE RENAME REPLACE RESTRICT ' +
             'RIGHT ROLLBACK ROW ROWS SAVEPOINT SELECT SET SUM TABLE TEMP TEMPORARY THEN ' +
             'TIES TO TRANSACTION TRIGGER UNBOUNDED UNION UNIQUE UPDATE USING VACUUM VALUES ' +
             'VIEW VIRTUAL WHEN WHERE WINDOW WITH WITHOUT TRUNCATE DESCRIBE SHOW ' +
             'PROCEDURE FUNCTION RETURNS RETURN DECLARE CURSOR FETCH OPEN CLOSE CALL ' +
             'SEQUENCE SCHEMA TYPE CAST COALESCE NULLIF GREATEST LEAST UPPER LOWER ' +
             'LENGTH SUBSTR TRIM REPLACE ROUND FLOOR CEIL NOW DATE_PART EXTRACT').split(' ')
            .filter(Boolean).forEach(k => words.kw.add(k));
        }

        return words;
    }

    // ── Autocomplete UI ───────────────────────────────────────────────────

    let acBox    = null;
    let acItems  = [];
    let acIndex  = -1;
    let wordList = null; // lazy init

    function getWordList() {
        if (!wordList) wordList = buildWordList();
        return wordList;
    }

    function getCaretWord() {
        const val   = ollamaText.value;
        const pos   = ollamaText.selectionStart;
        const left  = val.slice(0, pos);
        const match = left.match(/(\w+)$/);
        return match ? match[1] : '';
    }

    function replaceCaretWord(replacement) {
        const val  = ollamaText.value;
        const pos  = ollamaText.selectionStart;
        const left = val.slice(0, pos);
        const rest = val.slice(pos);
        const newLeft = left.replace(/(\w+)$/, replacement);
        ollamaText.value = newLeft + rest;
        const newPos = newLeft.length;
        ollamaText.setSelectionRange(newPos, newPos);
    }

    function closeAc() {
        if (acBox) { acBox.remove(); acBox = null; }
        acItems = [];
        acIndex = -1;
    }

    function getCaretCoords() {
        // Calcula posição aproximada do cursor no textarea usando um elemento espelho
        const ta    = ollamaText;
        const style = window.getComputedStyle(ta);
        const mirror = document.createElement('div');
        Object.assign(mirror.style, {
            position:   'absolute', visibility: 'hidden', whiteSpace: 'pre-wrap',
            wordWrap:   'break-word', overflow: 'hidden',
            top: '0', left: '0',
            font:        style.font,
            lineHeight:  style.lineHeight,
            padding:     style.padding,
            border:      style.border,
            width:       ta.offsetWidth + 'px',
        });
        const pos   = ta.selectionStart;
        const text  = ta.value.slice(0, pos);
        mirror.textContent = text;
        const span = document.createElement('span');
        span.textContent = '|';
        mirror.appendChild(span);
        document.body.appendChild(mirror);
        const rect   = ta.getBoundingClientRect();
        const srect  = span.getBoundingClientRect();
        const mrect  = mirror.getBoundingClientRect();
        document.body.removeChild(mirror);
        return {
            x: rect.left + (srect.left - mrect.left) + window.scrollX,
            y: rect.top  + (srect.top  - mrect.top)  + window.scrollY + 18,
        };
    }

    function showAc(candidates, typed) {
        closeAc();
        if (!candidates.length) return;

        const coords = getCaretCoords();
        acBox = document.createElement('div');
        acBox.id = 'ollama-ac';
        acBox.style.left = coords.x + 'px';
        acBox.style.top  = coords.y + 'px';

        candidates.forEach((c, i) => {
            const el = document.createElement('div');
            el.className = 'oa-item oa-' + c.type;
            // Negrito na parte digitada
            const word    = c.word;
            const boldPart = '<strong>' + word.slice(0, typed.length) + '</strong>';
            const rest     = word.slice(typed.length);
            el.innerHTML   = '<span class="oa-' + c.type + '">' + boldPart + rest + '</span>';
            el.addEventListener('mousedown', e => {
                e.preventDefault();
                applyItem(c.word);
            });
            acBox.appendChild(el);
            acItems.push(el);
        });

        document.body.appendChild(acBox);
        acIndex = -1;
    }

    function applyItem(word) {
        replaceCaretWord(word);
        closeAc();
        ollamaText.focus();
    }

    function moveAc(dir) {
        if (!acBox) return false;
        acItems[acIndex] && acItems[acIndex].classList.remove('oa-active');
        acIndex = (acIndex + dir + acItems.length) % acItems.length;
        acItems[acIndex].classList.add('oa-active');
        acItems[acIndex].scrollIntoView({ block: 'nearest' });
        return true;
    }

    function triggerAc() {
        const typed = getCaretWord();
        if (typed.length < 2) { closeAc(); return; }

        const upper    = typed.toUpperCase();
        const wl       = getWordList();
        const results  = [];
        const seen     = new Set();

        // Tabelas primeiro, depois colunas, depois keywords
        wl.tbl.forEach(w => {
            if (w.toUpperCase().startsWith(upper) && !seen.has(w)) {
                results.push({ word: w, type: 'tbl' });
                seen.add(w);
            }
        });
        wl.col.forEach(w => {
            if (w.toUpperCase().startsWith(upper) && !seen.has(w)) {
                results.push({ word: w, type: 'col' });
                seen.add(w);
            }
        });
        wl.kw.forEach(w => {
            if (w.startsWith(upper) && !seen.has(w)) {
                results.push({ word: w, type: 'kw' });
                seen.add(w);
            }
        });

        showAc(results.slice(0, 12), typed);
    }

    // ── Event listeners ───────────────────────────────────────────────────

    ollamaText.addEventListener('input', triggerAc);

    ollamaText.addEventListener('keydown', event => {
        if (acBox) {
            if (event.key === 'ArrowDown')  { moveAc(+1); event.preventDefault(); return; }
            if (event.key === 'ArrowUp')    { moveAc(-1); event.preventDefault(); return; }
            if (event.key === 'Tab' || event.key === 'Enter') {
                if (acIndex >= 0) {
                    applyItem(acItems[acIndex].querySelector('span').textContent);
                    event.preventDefault();
                    return;
                }
                closeAc();
            }
            if (event.key === 'Escape') { closeAc(); return; }
        }

        // Ctrl+Enter → dispara Ollama (comportamento original)
        if (isCtrl(event) && (event.keyCode == 13 || event.keyCode == 10)) {
            ollamaButton.onclick();
            event.stopPropagation();
        }
    });

    ollamaText.addEventListener('blur', () => {
        // Delay para permitir o mousedown do item de autocomplete disparar primeiro
        setTimeout(closeAc, 150);
    });

    document.addEventListener('scroll', closeAc, true);
    window.addEventListener('resize', closeAc);

    // ── Comportamento original ────────────────────────────────────────────

    function setSqlareaValue(value) {
        const sqlarea = qs('textarea.sqlarea');
        sqlarea.value = value;
        sqlarea.onchange && sqlarea.onchange();
    }

    ollamaButton.onclick = () => {
        closeAc();
        setSqlareaValue('-- Just a sec...');
        ajax(
            '',
            req => setSqlareaValue(req.responseText),
            'ollama=' + encodeURIComponent(ollamaText.value)
        );
    };

    ollamaText.onfocus = event => {
        alterClass(findDefaultSubmit(ollamaText), 'default');
        alterClass(ollamaButton, 'default', true);
        event.stopImmediatePropagation();
    };

    ollamaText.onblur = () => {
        alterClass(ollamaButton, 'default');
    };

})();
</script>

<?php
    }

    function screenshot() {
        return "https://raw.githubusercontent.com/guisaldanha/sql-ollama/refs/heads/main/screenshot.png";
    }

}