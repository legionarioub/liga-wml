# Mediador da liga (ABC)

O mediador é o host automático dos jogos da liga. Na hora de cada jogo marcado no site, ele abre o
**CM0102 GS Mediador.exe** com o save oficial e retoma como jogo em rede com o ABC. Depois espera os dois técnicos
entrarem e cria o amistoso Mandante x Visitante em **28/12** com as suspensões. Terminado o jogo, envia ao site:

- o placar, gols, cartões, lesões e notas, como resultado preliminar;
- os prints de Panorama Jogo, Estatísticas Jogo, Zonas de Ação, Relatório Jogo, Dados dos dois clubes,
  Classificações Jogadores e Táticas dos dois clubes;
- os arquivos `.tct` das táticas que os dois times usaram no pontapé inicial, para o VAR.

Só **um jogo por vez** roda no mediador, porque a porta de rede 6667 é uma só por computador.

## Peças

| Arquivo | Onde | O que é |
| --- | --- | --- |
| `CM0102 GS Mediador.exe` | pasta do GS Mod (ao lado do `cm0102 - DB 2002-03.exe`) | o jogo puro do GS, com o módulo da liga |
| `mediador\mediador.js` | qualquer pasta | o programa que conversa com o site e abre o jogo (precisa do Node.js 18+) |
| `mediador\mediador.json` | ao lado do `mediador.js` | a configuração (já preenchida para este computador) |
| `mediador\start-mediador.bat` | ao lado | duplo clique para ligar o mediador |
| `relay\start-relay.bat` | o relay da versão web | com `--bridge`, quem joga no navegador entra no jogo do mediador |

## Configurar (uma vez)

1. No `mediador.json`, confira:
   - `site`: o endereço do site da liga.
   - `key`: a mesma `host_key` do `C:\xampp\htdocs\liga\config.php`.
   - `exe` e `game`: o mediador e a pasta do GS Mod.
   - `save`: o save oficial (`WML ED21 Oficial.sav`).
   - `work`: a pasta onde cada jogo fica (save copiado, prints, log). Cada jogo usa ~160 MB, e pastas antigas podem ser apagadas.
2. No `liga\config.php`:
   - `mediator_ip`: o IP do VPS no **Radmin VPN**. É o endereço que quem joga pelo CM do PC digita.
   - `mediator_web`: deixe `10.66.0.1`. É o endereço que quem joga pelo navegador digita.
3. No `relay\start-relay.bat`, troque a última linha por
   `node game-relay.js --port 8090 --bridge 10.66.0.1=IP_DO_RADMIN`, com o mesmo IP do `mediator_ip`. Assim quem
   joga no navegador e digita `10.66.0.1` cai no mesmo jogo de quem entra pelo Radmin.
4. Ligue o `start-mediador.bat` e deixe a janela aberta. A cada 20 s ele olha o site.

## Para os técnicos

1. Marquem o jogo no site. Ele abre 30 min antes.
2. Entrem no jogo em rede, de um destes jeitos:
   - CM do PC: Radmin VPN ligado, **Jogo em Rede → Juntar-se a Jogo em Rede**, endereço = IP Radmin do VPS.
   - Navegador: botão **Entrar no jogo** do site, depois **Jogo em Rede → Juntar-se**, endereço `10.66.0.1`.
3. Na tela Estatuto Treinador: **Adicionar Treinador** → nome → nacionalidade → **escolha o seu time**.
   Só os dois times do jogo aparecem, e cada computador só pode pegar um deles.
4. Na tela do clube: **Assumir Controlo** → **Sim** → **Terminar**.
5. Quando os dois estiverem lá, o mediador cria o amistoso de 28/12 e libera. Os suspensos aparecem como **Sus**
   e não podem jogar. Joguem normalmente até o fim da partida.

## Testado aqui (Linux, mesmo código)

- Jogo em rede retomado do `WML ED21 Oficial.sav` com o ABC, e dois técnicos entrando pela rede:
  - a lista "Escolha Equipa" mostrou só Ophus FC e Xavante Club;
  - o amistoso foi marcado em 28/12;
  - o suspenso apareceu como "Sus".
- Os dias andaram até 28/12 com os técnicos parados.
- O resultado, os 9 prints e as 2 táticas chegaram no site de teste pelo `mediador.js`, de ponta a ponta.

## Falta testar

- Uma partida jogada de verdade pelos dois técnicos em rede. No teste, os técnicos eram robôs que não escalam o
  time, então a partida foi jogada pelos assistentes. Nesse caso o jogo (do GS) caiu no fim do dia 28/12, depois
  do resultado já enviado e antes dos prints.
  - Se isso acontecer com vocês, o resultado e as táticas chegam ao site do mesmo jeito; só os prints ficam faltando.
- Últimos Resultados não tem print (essa aba só existe na tela ao vivo da partida, do lado de quem joga).
