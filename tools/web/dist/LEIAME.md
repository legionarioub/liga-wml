# CM 01/02 GS Mod no navegador (versão web "pura")

Esta pasta é a versão web do Championship Manager 01/02 com o GS Mod v8, sem nenhuma mudança no jogo (o
"build puro"): o programa do jogo foi recompilado para WebAssembly e roda dentro do navegador (Chrome ou Edge no
computador). O servidor (o seu Windows Server com XAMPP) só entrega os arquivos; quem joga é o navegador de cada
jogador. Os saves ficam no navegador de cada um e podem ser enviados e baixados por botões na página. O jogo em
rede (LAN do jogo) funciona entre navegadores através de um pequeno programa no servidor (o "relay").

**Os arquivos do jogo (pasta do GS Mod) não vêm aqui**: você usa a sua própria pasta.

## Conteúdo

```
cm0102\                 -> copiar para C:\xampp\htdocs\cm0102
    index.html            a página
    cm0102.js, cm0102.wasm, cm0102.wasm.gz   o jogo
    .htaccess             cabeçalhos que o navegador exige (COOP/COEP) e o .wasm compactado
ferramentas\
    make_manifest.bat     gera a lista dos arquivos do jogo (manifest.txt); usa Python se houver, senão PowerShell
    make_manifest.py      o mesmo em Python
    make_manifest.ps1     o mesmo em PowerShell (não precisa instalar nada)
    game.htaccess         vai para dentro da pasta do jogo como .htaccess (o .bat copia sozinho)
relay\
    game-relay.js         o servidor de rede dos jogos (Node.js, sem dependências)
    start-relay.bat       inicia o relay
apache\
    httpd-cm0102.conf     configuração do Apache (proxy do WebSocket do relay)
```

## Instalação passo a passo

### 1. Copiar a página

Copie a pasta `cm0102` para `C:\xampp\htdocs\cm0102`.

### 2. Colocar a pasta do jogo

A página procura o jogo em `game` ao lado dela. Copie a sua pasta do GS Mod
(`C:\Users\rrbra\Documents\GS Mod v8 (DB Abril-22)`) para `C:\xampp\htdocs\cm0102\game`, por exemplo:

```
robocopy "C:\Users\rrbra\Documents\GS Mod v8 (DB Abril-22)" "C:\xampp\htdocs\cm0102\game" /E
```

A pasta precisa ter o exe do GS Mod v8 que esta versão foi feita: `cm0102 - DB 2002-03.exe` (7.389.184 bytes;
se na sua pasta ele se chama `cm0102_2002.exe`, também serve) e a pasta `Data` (o jogo lê `Data023`; se ela
não existir, a lista faz `Data023` apontar para `Data`).

(Alternativa sem copiar: servir a pasta de onde ela está com um `Alias` do Apache; veja o fim de
`apache\httpd-cm0102.conf`.)

### 3. Gerar a lista dos arquivos (manifest)

Rode `ferramentas\make_manifest.bat` (duplo clique, ou num prompt):

```
ferramentas\make_manifest.bat C:\xampp\htdocs\cm0102\game C:\xampp\htdocs\cm0102
```

Ele:
- escreve `C:\xampp\htdocs\cm0102\manifest.txt` (nomes e tamanhos de todos os arquivos do jogo);
- cria cópias compactadas `.gz` dos arquivos grandes ao lado deles (por exemplo `Data\language.ldb.gz`: o
  `language.ldb` tem 200 MB e vira 4 MB; sem isso cada jogador baixaria 200 MB ao abrir o jogo);
- copia `game.htaccess` para `game\.htaccess`.

**Rode de novo sempre que mudar algo na pasta do jogo** (outro banco de dados, fotos etc.).

### 4. Apache (XAMPP)

1. Copie `apache\httpd-cm0102.conf` para `C:\xampp\apache\conf\extra\`.
2. No fim de `C:\xampp\apache\conf\httpd.conf` acrescente:
   ```
   Include conf/extra/httpd-cm0102.conf
   ```
3. No mesmo `httpd.conf`, confira que estas linhas existem e **não** começam com `#`:
   ```
   LoadModule headers_module modules/mod_headers.so
   LoadModule proxy_module modules/mod_proxy.so
   LoadModule proxy_http_module modules/mod_proxy_http.so
   LoadModule proxy_wstunnel_module modules/mod_proxy_wstunnel.so
   LoadModule rewrite_module modules/mod_rewrite.so
   ```
4. Reinicie o Apache no painel do XAMPP.

### 5. HTTPS (obrigatório)

O navegador só roda o jogo (ele usa várias threads, `SharedArrayBuffer`) numa página **segura**: HTTPS, ou
`http://localhost` no próprio servidor. Para os jogadores de fora você precisa de:

- um nome de domínio apontando para o IP do VPS (pode ser um gratuito, como DuckDNS);
- um certificado: o mais simples no Windows é o **win-acme** (https://www.win-acme.com), que pega um certificado
  Let's Encrypt grátis e o renova sozinho. Configure o `C:\xampp\apache\conf\extra\httpd-ssl.conf` com os arquivos
  do certificado (`SSLCertificateFile`, `SSLCertificateKeyFile`, `SSLCertificateChainFile`);
- a porta 443 liberada no firewall do Windows e do provedor do VPS. A porta do relay (8090) **não** deve ser
  aberta: só o Apache fala com ele.

Teste: `https://seu-dominio/cm0102/`. Se a página disser que precisa dos cabeçalhos COOP/COEP, o `.htaccess`
não está sendo lido (confira `AllowOverride All`, que está no `httpd-cm0102.conf`) ou o `mod_headers` está
desligado.

### 6. O relay (jogo em rede)

1. Instale o Node.js (versão LTS, https://nodejs.org).
2. Copie a pasta `relay` para, por exemplo, `C:\cm0102-relay`.
3. Rode `start-relay.bat`. Deve aparecer `game-relay: ws://127.0.0.1:8090/net`.

Para ele iniciar junto com o Windows, crie uma tarefa agendada (num prompt como administrador):

```
schtasks /Create /TN "CM0102 relay" /SC ONSTART /RU SYSTEM /TR "\"C:\Program Files\nodejs\node.exe\" C:\cm0102-relay\game-relay.js --port 8090"
schtasks /Run /TN "CM0102 relay"
```

(ou use o NSSM, https://nssm.cc, para instalá-lo como serviço.) Para ver se está no ar, abra no servidor
`http://127.0.0.1:8090/`: ele responde com o número de jogos abertos.

## Como jogar

- Abra `https://seu-dominio/cm0102/` no Chrome ou no Edge (computador). A primeira abertura baixa uns 20 MB
  (o jogo e os dados da tela inicial); criar um jogo novo baixa mais uns 50 MB (o banco de dados).
- **Enviar save**: escolhe um `.sav` do seu PC e coloca na pasta de saves do jogo (no navegador). Depois, no
  jogo, `Retomar Jogo Gravado` (se a lista já estava aberta, saia e entre de novo). Saves grandes (150 MB)
  levam alguns segundos.
- **Baixar save**: escolha o save na lista ao lado e clique; o navegador baixa o arquivo `.sav`, que também abre
  no jogo no Windows.
- **Apagar save**: tira o save do navegador (baixe antes se quiser guardar).
- Os saves que o jogo grava ficam guardados no navegador (IndexedDB) e continuam lá ao fechar e abrir a página.
  Eles ficam só naquele navegador daquele computador: para jogar em outro lugar, baixe e envie.
- **Tela cheia**: botão abaixo do jogo.

### Jogo em rede

O navegador não pode receber conexões, então o jogo em rede passa pelo relay do servidor. Cada navegador tem um
**endereço de rede** próprio, mostrado abaixo do jogo (por exemplo `10.66.23.145`). Ele funciona como o endereço
IP do computador numa LAN:

1. Quem cria o jogo: `Jogo em Rede` → `Iniciar Jogo em Rede` (jogo novo) ou `Retomar Jogo em Rede` (a partir
   de um save que está no navegador dele, por exemplo um enviado com **Enviar save**), como sempre. O próprio jogo
   mostra o endereço na tela `Estatuto Treinador` ("Endereço IP do Servidor: 10.66.x.y") e a página mostra
   "Jogo em rede aberto: o outro jogador digita 10.66.x.y para entrar". Passe esse endereço para os amigos.
2. Quem entra: `Jogo em Rede` → `Juntar-se a Jogo em Rede`, digite o endereço do anfitrião no campo
   **Juntar-se** (ex.: `10.66.23.145`) e clique em `Seguinte` (duas vezes: a primeira fecha o campo).
   - Jogo novo: aparece a tela `Escolha Nome` do anfitrião; siga criando o treinador.
   - Jogo de um save: aparece `Estatuto Treinador`; clique no seu treinador, `Sim` em "Reassumir controlo",
     e depois `Terminar`.

O save do jogo em rede fica no navegador de quem criou o jogo (ele grava e pode baixar).

A lista de jogos da tela de entrar fica vazia (ela usa broadcast de LAN, que não existe no navegador): é preciso
digitar o endereço. O endereço é sorteado na primeira vez e fica guardado no navegador; para escolher um fácil de
lembrar, digite outro `10.66.x.y` no campo ao lado e clique em `Trocar` (vale depois de recarregar a página). Dois
navegadores não podem criar jogo com o mesmo endereço ao mesmo tempo (a página avisa).

## Limitações desta primeira versão

- Sem som.
- Só computador (Chrome/Edge; Firefox deve funcionar; Safari não foi testado). Uns 1,5 GB de memória livre.
- Todos os saves guardados no navegador são carregados na memória ao abrir a página: com muitos saves de 150 MB
  a página fica pesada. Baixe e apague os que não usa.
- O jogo grava o save no navegador cerca de 1,5 s depois de terminar de gravar; não feche a página logo após
  `Gravar Jogo`.
- Impressão: as telas de impressão do jogo não geram arquivo para baixar.
- Logo depois de a página abrir, o primeiro clique no jogo às vezes não pega: clique de novo.
