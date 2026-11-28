# Como contribuir

Sugestões e relatos de problema são bem-vindos: abra uma *issue* com o formulário de cada um.

Para código:

- **Nunca envie arquivos do jogo**: o executável, o GS Mod, os dados, as imagens ou os saves.
- **Nunca envie senhas e chaves**: `config.php`, `mediador.json` e as chaves do Syncthing ficam só no servidor
  (use `config.sample.php` e `mediador.sample.json`).
- O site da liga fica em `tools/web/liga`, o mediador em `tools/web/mediador` e o host automático em
  `src/recomp_rt/win/liga_host.c`. Os guias de instalação estão em `tools/web/dist`.
- Teste numa cópia (o site roda com SQLite: `'dsn' => 'sqlite:' . __DIR__ . '/data/liga.sqlite'`) antes de
  mandar para o servidor da liga.
- A base recompilada do CM 01/02 vem do projeto
  [CM 01/02: Bosman Edition](https://github.com/maxevans60/cm0102-bosman-edition); o que for dessa base
  (o jogo em si, fora da liga) vale mais a pena levar para lá.
