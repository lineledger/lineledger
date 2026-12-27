; Added to the Windows installer. It takes the old version away before it puts in the new
; one, so it asks first. An update that installs itself, or a silent install, doesn't ask.
!macro customInit
  ${IfNot} ${Silent}
    ReadRegStr $0 SHELL_CONTEXT "${UNINSTALL_REGISTRY_KEY}" DisplayVersion
    ${If} $0 != ""
      ${If} $LANGUAGE == 1036
      ${OrIf} $LANGUAGE == 3084
        StrCpy $1 "LineLedger $0 est déjà installé.$\r$\n$\r$\nLe remplacer par LineLedger ${VERSION} ? Vos livres sont conservés."
      ${Else}
        StrCpy $1 "LineLedger $0 is already installed.$\r$\n$\r$\nReplace it with LineLedger ${VERSION}? Your books are kept."
      ${EndIf}
      MessageBox MB_OKCANCEL|MB_ICONQUESTION|MB_SETFOREGROUND "$1" IDOK replace
      Quit
      replace:
    ${EndIf}
  ${EndIf}
!macroend
