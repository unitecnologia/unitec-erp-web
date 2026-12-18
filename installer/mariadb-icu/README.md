# ICU redistribuivel para MariaDB 11.4.5

O MariaDB 11.4.5 importa `icuin.dll` e `icuuc.dll` com simbolos sem sufixo de versao.
O ZIP oficial do MariaDB nao inclui essas DLLs.

## O que pode ir no instalador

- Binarios oficiais ICU 72.1 Win64 (`icudt72.dll`, `icuuc72.dll`, `icuin72.dll`)
- `LICENSE` Unicode/ICU (obrigatorio na redistribuicao)
- Shims `icuuc.dll` e `icuin.dll` desta pasta (`prebuilt\`), que encaminham para `*_72`

Download:

https://github.com/unicode-org/icu/releases/download/release-72-1/icu4c-72_1-Win64-MSVC2019.zip

## O que nao pode ir no instalador

- `icu.dll`, `icuin.dll`, `icuuc.dll` copiados de `C:\Windows\System32`
- DLLs ICU do PHP (`icuin75.dll` e semelhantes)

Os shims em `prebuilt\` sao gerados a partir de `icuuc_shim.c` e `icuin_shim.c`.
