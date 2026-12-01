CHANGE LOGS FOLDER
==================

ANO ITO : Dito nakasulat ang mga change log ng system. Bawat version ay isang
          .txt file. Ito ang binabasa ng "Change Logs" (admin) at "What's New"
          (user) na pop-up (icon sa kanang-itaas, katabi ng bell).

PAANO MAGDAGDAG : Gumawa ng bagong file dito. Kusa itong lalabas sa pop-up;
          walang code na babaguhin. Ang pinakamataas na version ang "Latest"
          at siyang unang nakabukas.

FORM   : Sa staging admin, Change Logs pop-up > New version o Edit (kailangan ang
          permission na Control Panel: Commit and pull request). Ang worker ng
          Control Panel ang sumusulat ng file; lalabas ito sa Changed files at
          kasama sa susunod na commit / release. Puwede pa ring isulat nang mano-mano.

PANGALAN NG FILE (dapat eksakto):

    changelog-vX.XX.txt        hal. changelog-v1.11.txt, changelog-v2.00.txt

    Hindi pinapansin ang ibang file (gaya nitong README.txt, mga backup, o
    maling pangalan gaya ng changelog-1.11.txt o changelog-v1.1.txt).

LAMAN NG FILE (ganito lagi):

    title: text here
    version: v1.11
    update: Major
    date & time: 2026-11-14 09:30
    improve:
    - change 1
    - change 2

    any text here:
    - list here
    - list here

MAJOR / MINOR UPDATE ("update:" sa itaas ng file):
  - Major : may bagong feature o module, o nagbago ang proseso / paraan ng
            paggamit (hal. bagong pop-up forms, bagong stock flow).
            Tataas ang unang numero:  v2.00 -> v3.00
  - Minor : maliliit na ayos, bug fix, o pagbabago sa itsura / text lang.
            Tataas ang huling numero: v2.00 -> v2.01
  - Lumalabas ito bilang badge sa tabi ng version sa Change Logs pop-up.
    Optional: kapag wala, walang badge.

KAILAN MAGDADAGDAG NG VERSION:
  - Isang version lang ang ginagamit habang nasa iisang branch / pull
    request. Idagdag lang ang mga pagbabago sa file ng version na iyon.
  - Bagong version (bagong file) lang kapag na-approve at na-merge na sa
    main ang pull request. Ang susunod na pagbabago pagkatapos noon ay
    isusulat na sa bagong version (hal. v2.00 -> v2.01 kung Minor,
    v2.00 -> v3.00 kung Major).

MGA TUNTUNIN :
  - "date & time" ay optional. Kapag wala o blangko, ang oras kung kailan
    na-save ang file ang gagamitin.
  - Kahit anong linya na nagtatapos sa ":" (hal. "improve:", "fix:", "new:",
    "security:", "notes:") ay nagiging badge. Pwedeng marami sa isang file.
  - Ang linyang nagsisimula sa "- " ay bullet sa ilalim ng badge sa itaas nito.
  - SINO ANG MAKAKAKITA (unahan ng bullet):
      - text          admin portal lang
      - [all] text    admin at user portal
      - [user] text   user portal lang ("What's New"); simpleng salita, walang
                      dev na termino, at walang detalye ng security
    "users title:" sa itaas ng file = title na nakikita ng users (optional).
    Ang version na walang [all] o [user] ay hindi lalabas sa user portal.
  - "format: html" sa itaas ng file = galing sa form; puwede ang bold, italic,
    highlight, link, atbp. (<strong>, <em>, <mark>, <a>). Ang linyang nagsisimula
    sa "| " ay hindi bullet (talata, quote, numbered list). Nililinis ang HTML
    bago ipakita. Kapag wala ang linyang ito, plain text ang buong file.
  - Ang version na sinusunod ay ang nasa PANGALAN NG FILE.

Binabasa ng : ITSM/shared/helpers/changelog.php
