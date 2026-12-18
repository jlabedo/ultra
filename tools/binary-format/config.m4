PHP_ARG_ENABLE([binary_format], [whether to enable binary_format],
  [AS_HELP_STRING([--enable-binary-format], [Build the experimental BinaryFormat extension])],
  [no])

if test "$PHP_BINARY_FORMAT" != "no"; then
  PHP_NEW_EXTENSION([binary_format], [binary_format.c], [$ext_shared])
fi
