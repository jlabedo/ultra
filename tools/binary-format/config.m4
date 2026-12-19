PHP_ARG_ENABLE([binary], [whether to enable binary],
  [AS_HELP_STRING([--enable-binary], [Build the binary extension])],
  [no])

if test "$PHP_BINARY" != "no"; then
  PHP_NEW_EXTENSION([binary], [binary.c], [$ext_shared])
fi
