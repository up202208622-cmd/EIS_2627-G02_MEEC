# Revisão de integração – falhas encontradas e o que fizemos

Revisão feita a 7 de dezembro de 2026, depois de juntar as branches (núcleo do Gonçalo, módulo do Miguel e rotas do Rafael) na branch `integracao`.
Como foi feita: leitura do código por três revisores (correção e segurança, falhas silenciosas, cobertura de testes), 85 pedidos reais à API
(login, permissões, acesso a dados de outros utilizadores, injeção de SQL, uploads maliciosos), uma passagem do axe-core (ferramenta que mede acessibilidade)
nas 16 páginas e os testes automáticos de PHP.

Este documento serve para duas coisas: saber o que ainda falta corrigir e ter, para o relatório, o **motivo** de cada correção.

Estado: **Corrigido** (já no repositório, com teste), **Aberto** (por corrigir), **Decisão** (a equipa tem de escolher).

---

## A. Corrigido durante a integração

| # | Falha | Porque é um problema | O que fizemos | Prova |
|---|---|---|---|---|
| A1 | O `.gitignore` tinha `config.php` e, no Windows, isso apanhava também `src/Core/Config.php` | A classe de configuração do Gonçalo ficou fora do commit. Quem clonasse o repositório não conseguia arrancar a API | Regra passou a `/config.php` (só o da raiz) e a classe foi adicionada | `git ls-files` já lista `src/Core/Config.php` |
| A2 | No e-POD (comprovativo de entrega), enviar o código como lista (`{"code":["1"]}`) dava erro 500 | Um erro 500 deixa a aplicação sem resposta útil e pode esconder falhas reais nos registos | O controller passa a usar `Request::text()`; a validação responde 422 | `tests/run_review.php` (falha 6) |
| A3 | Depois de 5 códigos errados a mensagem diz "Contact the staff", mas o Staff não tinha como desbloquear | A entrega nunca se concluía e a rota do estafeta ficava aberta para sempre (só pode haver uma rota ativa por estafeta) | Novo `POST /api/staff/orders/{id}/unlock-code` | `tests/run_epod.php` |
| A4 | A API não enviava cabeçalhos de segurança | Sem `nosniff` o browser pode tratar um ficheiro carregado como código; sem `X-Frame-Options` outro site pode embeber a aplicação (clickjacking) | `X-Content-Type-Options`, `X-Frame-Options` e `Referrer-Policy` em `bootstrap.php` | verificado nos cabeçalhos das respostas |
| A5 | `src/`, `sql/` e `tests/` podiam ser abertos pelo browser (o `schema.sql` tem os hashes das contas de demonstração) | Expõe estrutura da base de dados e código a quem não devia ver | `.htaccess` com `Require all denied` nas três pastas | ficheiros `.htaccess` |
| A6 | Contraste das etiquetas pequenas (`#9fb0bf` e `#8396a8` sobre branco, 2,2 a 3:1) | O mínimo da norma WCAG AA (acessibilidade web) é 4,5:1; quem tem baixa visão não as lê | Cinzento passou a `#5f7284` nos 4 ficheiros CSS | axe-core: 0 falhas de contraste |
| A7 | Os mapas tinham `role="img"` mas contêm botões de zoom | Um elemento "imagem" não deve conter controlos; leitores de ecrã tratam mal | `role="group"` nos mapas | axe-core |

## B. Corrigido a seguir à revisão de código (falhas 2 a 7)

| # | Falha | Exemplo concreto | Correção | Teste |
|---|---|---|---|---|
| B2 | O limite de 5 códigos errados podia ser contornado com pedidos em paralelo | Quem enviasse 200 pedidos ao mesmo tempo fazia todos lerem "0 erros" antes de qualquer um contar. Com 6 dígitos (1 milhão de hipóteses) o limite deixava de servir | A tentativa é reservada **antes** de comparar o código, num único `UPDATE ... WHERE failed_attempts < 5`. Só cabem 5 no total | de 100 tentativas só 5 são aceites |
| B3 | Dois "Start" em simultâneo podiam deixar duas rotas em curso | O estafeta com duas rotas planeadas carrega no botão em dois separadores | O arranque bloqueia a linha do estafeta e confirma dentro da transação que não há outra rota ativa | `RouteRepository::start` devolve `active` ao 2.º arranque |
| B4 | Uma encomenda podia ser entregue sem a rota ter começado | Encomenda aceite (`Initiated`) com o código certo ficava `Completed` | Só se entrega uma encomenda `In Progress`; o `UPDATE` também exige esse estado | `ORDER_NOT_STARTED` (409) |
| B5 | `start` falhava com "rota já ativa" quando a anterior já estava toda entregue | O estafeta entrega tudo e vai logo iniciar outra rota sem abrir a lista | `start` fecha primeiro as rotas terminadas | rota 3 fecha sozinha ao iniciar a seguinte |
| B6 | Listas ou espaços no lugar de texto davam erro 500 em vários sítios | `{"email":[]}` no login, `?status[]=x` na lista do Staff, `" insurance"` num certificado | `Request::text()`, `Request::queryText()` e `Validator::raw()`; o serviço usa os valores já validados | 422 em vez de 500 (testes e pedidos reais) |
| B7 | Quem se registava com espaços no início ou no fim da password nunca conseguia entrar | O registo guardava a password sem espaços e o login usava-a com espaços | Passwords nunca passam por `trim()`; a confirmação compara os valores crus | registo com `"  Abc12345  "` e login iguais |

## C. Aberto

| # | Falha | Gravidade | Ideia de correção | Esforço |
|---|---|---|---|---|
| C1 | O login não limita tentativas | Importante | Tabela `login_attempts` (email + IP + hora) e bloqueio de 15 min depois de 5 falhas | Média (muda o `schema.sql`) |
| C2 | Certificados órfãos: se o 2.º ficheiro falha a gravar o 1.º fica no disco; ao substituir um certificado o antigo nunca é apagado | Menor | Gravar dentro do `try` e apagar o ficheiro antigo depois de o `UPDATE` ter sucesso | Pequena |
| C3 | Se apagar um ficheiro falha durante a limpeza, esse erro substitui o original (por ex. a matrícula duplicada deixa de ser mostrada). O mesmo com `rollBack` | Menor | Proteger a limpeza com `try/catch`, registar e voltar a lançar o erro original | Pequena |
| C4 | O OSRM (serviço de rotas) falha e o registo só diz "não respondeu" | Menor | Registar o erro do `curl` e o código HTTP | Pequena |
| C5 | Staff: uma falha numa atualização automática troca a tabela toda por "Could not load…" e uma sessão expirada não vai para o login | Menor | Manter a última tabela, mostrar aviso, redirecionar no 401 | Média |
| C6 | Estafeta: se a sessão expira, as propostas de encomenda param sem aviso | Menor | Depois de N falhas ou 401 mostrar "ligação perdida" ou ir para o login | Pequena |
| C7 | Perfil: um erro engolido pode deixar dados de demonstração no formulário e o utilizador guardar por cima dos reais | Menor | Ignorar só falhas de rede, mostrar mensagem nas outras | Pequena |
| C8 | `X-Powered-By: PHP` visível nas respostas | Informação | `expose_php = Off` no `php.ini` do XAMPP | Pequena |
| C9 | Painel de frota do Miguel (`<div id="fleet-panel">`) ainda não está no `courier.html` | Funcionalidade | Acrescentar o `div` e os 3 ficheiros (`fleet-common.js`, `courier-fleet.js`, `courier-fleet.css`) | Pequena |
| C10 | Duas secções do estafeta sem nome único para leitores de ecrã (`#vehicles`, `#history`) | Menor | `aria-labelledby` diferente em cada uma | Pequena |

## D. Decisões da equipa

- **WP1 (encomendas, preços, pagamento) e WP4 (dashboard, exportar CSV):** não têm backend. `client.js`, `admin.js`, `staff-orders.js` e `courier.js` trabalham com dados de demonstração. Se não chegarem a tempo, o relatório tem de dizer claramente que essas páginas são demonstração.
- **Lista antiga "My deliveries" do estafeta:** duplica o "Route planner" (que usa a API). Ficar com um dos dois.
- **Testes em falta** (os 5 a escrever primeiro): registo (papel `admin` ignorado), login (pendente e mensagem igual para erros), router (a rota `/courier/routes/available` tem de ganhar a `/courier/routes/{id}`), permissões por perfil e descarga do código de entrega por outro cliente.
- **Testes em SQLite, não em MySQL:** o SQLite não aplica chaves estrangeiras, não distingue maiúsculas e minúsculas como o MySQL nos campos únicos e devolve decimais como número (o MySQL como texto). Convém uma passagem final dos testes de ponta a ponta no XAMPP.

## E. O que correu bem (também vale no relatório)

- Todas as consultas à base de dados usam parâmetros preparados (PDO): não há injeção de SQL.
- Os tipos de ficheiro dos certificados são verificados pelo conteúdo e não pela extensão; um `.php` disfarçado de `.pdf` é recusado.
- Um estafeta não vê nem altera rotas, veículos, certificados ou códigos de outro (devolve 404).
- Login com a mesma mensagem para email inexistente e password errada (não se descobre que emails existem).
- Cookie de sessão com `HttpOnly` e `SameSite=Lax`; o identificador muda no login.
- O texto dos utilizadores é escapado no front-end antes de entrar no HTML.

## Como repetir a verificação

```
php tests/check_sql_params.php
php tests/run.php          # veículos, despacho, contas (Miguel)
php tests/run_routes.php   # rotas e OSRM (Rafael)
php tests/run_epod.php     # bloqueio e desbloqueio do código
php tests/run_review.php   # falhas 2 a 7 desta revisão
```
