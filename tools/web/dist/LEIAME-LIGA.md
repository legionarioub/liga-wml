# Site da liga + cliente da liga

O cliente normal continua em `/cm0102/` (só jogar). A liga tem duas partes novas:

- `liga/`: o site (PHP + MySQL do XAMPP), no estilo do Copa Fácil.
- `cm0102/liga.html`: o mesmo jogo com a barra da liga em cima (aberto pelo botão "Entrar no jogo" do site).

## Instalar (uma vez)

1. Copie a pasta `liga` para `C:\xampp\htdocs\liga`.
2. Copie `cm0102\liga.html` e `cm0102\liga-client.js` para `C:\xampp\htdocs\cm0102\` (ao lado do `index.html`).
3. No painel do XAMPP, ligue o **MySQL** (Start) junto com o Apache.
4. Em `C:\xampp\htdocs\liga`, copie `config.sample.php` para `config.php` e, no `config.php`, troque
   `host_key` por uma frase longa só sua (é a chave do mediador ABC). O resto já vem certo para o XAMPP
   (usuário `root` sem senha; o banco `liga` é criado sozinho). Em `mediator_ip` coloque o IP do VPS no
   Radmin VPN: a página do jogo mostra esse endereço para quem preferir jogar pelo CM do próprio PC.
5. Abra `https://SEU-ENDERECO/liga/`. Na primeira vez ele pede para criar o **administrador**.

## Deixar a Série A 21 pronta (demonstração)

1. **Painel → Importar Copa Fácil → Importar do arquivo incluído.** Cria as 36 equipes com escudos, os grupos
   A–D, as 8 rodadas e os 144 jogos com os placares já disputados. A classificação fica igual à do Copa Fácil.
   A 4ª rodada (a que está em andamento lá) cai na semana atual.
2. **Painel → Equipes → "Baixar escudos externos para o servidor"** (opcional: guarda os escudos no VPS).
3. Em cada equipe, preencha **"Nome do clube no save"** (o nome do clube dentro do save da liga).
4. **Painel → Usuários**: crie um usuário para cada técnico, escolha o time dele e passe a senha pelo WhatsApp.
   Crie também os **moderadores** (papel Moderador).
5. Na competição (Painel → Competições → a Série A), ajuste **"Data no jogo da 1ª rodada"** (ex.: `28/08/2002`)
   e clique em **Recalcular datas**: cada rodada ganha o dia do jogo em que a partida acontece.

## Como funciona uma rodada

1. Os dois técnicos combinam no WhatsApp. Um informa dia e hora na página do jogo; o outro clica **OK**.
   O jogo fica **Marcado**.
2. **30 minutos antes** aparece **"Entrar no jogo"** para os dois. A sala mostra quem está presente.
3. **15 minutos depois do horário**, se só um entrou, ele vê **Pedir WO** (3 x 0 automático) ou **Remarcar**.
4. Terminado o jogo, o resultado entra como **"Resultado preliminar"** (já conta na classificação; dá para
   desligar em Configuração). A moderação confere gols, cartões, lesões e suspensões, corrige se precisar e clica
   **Aprovar**.
5. Suspensões são calculadas sozinhas: 3 amarelos = 1 jogo, vermelho = 1 jogo (configurável). A moderação pode
   lançar uma suspensão a mais (evento "Suspensão", com o número de jogos).
6. **VAR**: o técnico escreve o motivo e clica **Pedir VAR** (no site ou na barra do cliente). O pedido aparece em
   **Painel → VAR**, com o arquivo para baixar e o campo da decisão (ex.: WO por tática modificada; o WO se
   aplica na página do jogo, em Moderação → Situação: WO).

Formatos ao criar competição: pontos corridos, grupos, grupos cruzados (A×B), **fase de liga estilo Champions**
(N jogos sorteados, tabela por grupo, como a Série A 21), copa (mata-mata) e grupos + mata-mata
("Classificados por grupo" > 0, depois **Gerar próxima fase do mata-mata**). Votações em **Painel → Votações**
(sugere o "Craque da rodada" com os goleadores).

## API do cliente (para o mediador e a fase 2)

| Endereço | O que faz |
| --- | --- |
| `GET liga/api/match.php?m=ID&t=CHAVE` | dados do jogo: times, nome no save, data no jogo, suspensos, horários |
| `POST liga/api/presence.php` (m, t) | "estou na sala" |
| `POST liga/api/result.php` (JSON) | placar + eventos (`side`, `player`, `type`: goal, pen, own, assist, yellow, red, injury) |
| `POST liga/api/shot.php` (m, label, file) | um print |
| `POST liga/api/var.php` (m, note, file) | pedido de VAR com arquivo |

`t` é a chave do técnico (vai no link "Entrar no jogo"); o mediador usa `k` = `host_key` do `config.php`
(ou o cabeçalho `X-Liga-Host`).

## O que ainda não está pronto

- **Fase 2 (runtime):** abrir o save já no dia do jogo e na partida, bloquear vendas, aplicar as suspensões no
  motor, prints automáticos de todas as abas e das duas táticas, ler gols/cartões/lesões da memória do jogo e
  salvar a cópia da tática no VAR. Hoje a barra do cliente envia prints da tela atual (um por aba, escolhendo
  o nome) e o VAR manda a tela atual.
- **Fase 3:** o mediador ABC automático: uma instância host no VPS com o ABC, aberta para os dois caminhos
  (CM do PC pelo Radmin VPN e navegador pelo relay), que espera os técnicos dos dois times do jogo, avisa a
  presença ao site (`presence.php` com `k` e `team=home|away`, já pronto), só avança quando os dois estão lá e,
  no fim, tira os prints e envia o resultado mesmo que os dois saiam.
