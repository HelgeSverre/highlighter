# A small package set and NixOS module, written the way nixpkgs code usually is.
{ pkgs ? import <nixpkgs> { }, lib ? pkgs.lib, version ? "1.4.0", ... }:

let
  /* Settings shared by the package and the service. */
  defaults = rec {
    port = 8080;
    ratio = 0.75;
    scale = 1.5e3;
    name = "greeter-${version}";
    logDir = "/var/log/${name}";
  };

  src = pkgs.fetchurl {
    url = https://example.org/releases/greeter.tar.gz;
    sha256 = lib.fakeSha256;
  };

  mkGreeting = { name, punctuation ? "!", ... }@args:
    "Hello, ${name}${punctuation} \"${toString (builtins.length (builtins.attrNames args))}\"\n";

  double = x: x * 2;
  both = a: b: a ++ b;
in
assert defaults.port > 1024;
with lib;
{
  package = pkgs.stdenv.mkDerivation {
    pname = "greeter";
    inherit version src;
    patches = [ ./fix-build.patch ../shared/extra.patch ~/local/tweak.patch ];
    buildInputs = optionals pkgs.stdenv.isLinux [ pkgs.openssl ];
    meta.description = "Says hello";
    meta.license = lib.licenses.mit;
    installPhase = ''
      mkdir -p $out/bin
      echo "port is ''${PORT}" > $out/share/info
      install -m755 greeter $out/bin/greeter-${version}
      printf '%s\n' ''\n done
    '';
  };

  module = { config, lib, ... }: {
    options.services.greeter.enable = lib.mkEnableOption "the greeter";
    options.services.greeter.port = lib.mkOption {
      type = lib.types.port;
      default = defaults.port;
    };
    config = lib.mkIf config.services.greeter.enable {
      environment.etc."greeter.conf".text = builtins.toJSON { inherit (defaults) port; };
      systemd.services.${defaults.name}.wantedBy = [ "multi-user.target" ];
    };
  };

  values = {
    flags = [ true false null ];
    merged = { a = 1; } // { b = 2; };
    check = if defaults.ratio >= 0.5 && !false then double 21 else throw "bad ratio";
    fallback = defaults.missing or "none";
    hasPort = defaults ? port;
    implied = true -> false;
    nixPath = <nixpkgs/lib>;
    both = both [ 1 ] [ 2 ];
    greeting = mkGreeting { name = "Ada"; };
  };
}
