{
  description = "Meal planner PHP 8.3 development environment";

  inputs.nixpkgs.url = "github:NixOS/nixpkgs/nixpkgs-unstable";

  outputs = { nixpkgs, ... }:
    let
      systems = [ "aarch64-darwin" "x86_64-darwin" "aarch64-linux" "x86_64-linux" ];
      forAllSystems = nixpkgs.lib.genAttrs systems;
    in {
      devShells = forAllSystems (system:
        let
          pkgs = import nixpkgs { inherit system; };
          php = pkgs.php83.withExtensions ({ enabled, all }: pkgs.lib.unique (enabled ++ [
            all.pdo_sqlite all.mbstring all.dom all.xmlwriter all.curl
          ]));
        in {
          default = pkgs.mkShellNoCC {
            packages = [ php php.packages.composer pkgs.sqlite ];
          };
        });
    };
}
