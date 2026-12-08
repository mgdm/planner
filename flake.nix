{
  description = "Meal planner development environment and Proxmox LXC image";

  inputs.nixpkgs.url = "github:NixOS/nixpkgs/nixpkgs-unstable";

  outputs = { self, nixpkgs, ... }:
    let
      systems = [ "aarch64-darwin" "x86_64-darwin" "aarch64-linux" "x86_64-linux" ];
      forAllSystems = nixpkgs.lib.genAttrs systems;
      plannerPhp = pkgs: pkgs.php83.withExtensions ({ enabled, all }: pkgs.lib.unique (enabled ++ [
        all.pdo_sqlite all.mbstring all.dom all.xmlwriter all.curl
      ]));
      plannerPackage = pkgs: php: php.buildComposerProject2 {
        pname = "meal-planner";
        version = "1.0.0";
        inherit php;
        src = pkgs.lib.fileset.toSource {
          root = ./.;
          fileset = pkgs.lib.fileset.unions [
            ./composer.json ./composer.lock ./bin ./database ./public ./schemas ./src ./templates
          ];
        };
        vendorHash = "sha256-X2HQZ/uraioMBhQDL0vXoP3GFTm0bFBQB3UZT3qP/fw=";
      };
    in {
      packages = forAllSystems (system:
        let pkgs = nixpkgs.legacyPackages.${system};
        in {
          meal-planner = plannerPackage pkgs (plannerPhp pkgs);
        } // nixpkgs.lib.optionalAttrs (system == "x86_64-linux") {
          proxmox-lxc = self.nixosConfigurations.planner.config.system.build.tarball;
        });

      nixosConfigurations.planner = nixpkgs.lib.nixosSystem {
        system = "x86_64-linux";
        modules = [
          ./nix/proxmox-lxc.nix
          ({ pkgs, ... }:
            let php = plannerPhp pkgs;
            in { _module.args = { inherit php; planner = plannerPackage pkgs php; }; })
        ];
      };

      devShells = forAllSystems (system:
        let
          pkgs = import nixpkgs { inherit system; };
          php = plannerPhp pkgs;
        in {
          default = pkgs.mkShellNoCC {
            packages = [ php php.packages.composer pkgs.sqlite ];
          };
        });
    };
}
