{ config, modulesPath, php, planner, ... }:

let
  app = "${planner}/share/php/meal-planner";
  database = "/var/lib/meal-planner/planner.sqlite";
in {
  imports = [ (modulesPath + "/virtualisation/proxmox-lxc.nix") ];

  system.stateVersion = "26.05";
  nix.settings.experimental-features = [ "nix-command" "flakes" ];
  networking.firewall.allowedTCPPorts = [ 80 ];
  services.openssh.enable = false;
  services.tailscale = {
    enable = true;
    interfaceName = "userspace-networking";
  };

  users.groups.meal-planner = { };
  users.users.meal-planner = {
    isSystemUser = true;
    group = "meal-planner";
  };

  systemd.services.planner-migrate = {
    description = "Migrate the meal planner database";
    environment.DB_PATH = database;
    serviceConfig = {
      Type = "oneshot";
      RemainAfterExit = true;
      User = "meal-planner";
      Group = "meal-planner";
      StateDirectory = "meal-planner";
      StateDirectoryMode = "0750";
      ExecStart = "${php}/bin/php ${app}/bin/migrate.php";
    };
  };

  services.phpfpm.pools.planner = {
    phpPackage = php;
    user = "meal-planner";
    phpEnv.DB_PATH = database;
    settings = {
      "listen.owner" = config.services.nginx.user;
      "listen.mode" = "0600";
      pm = "ondemand";
      "pm.max_children" = 4;
    };
  };
  systemd.services.phpfpm-planner = {
    requires = [ "planner-migrate.service" ];
    after = [ "planner-migrate.service" ];
    restartTriggers = [ planner ];
  };

  services.nginx = {
    enable = true;
    virtualHosts.planner = {
      default = true;
      root = "${app}/public";
      locations."/" = {
        index = "index.php";
        tryFiles = "$uri /index.php$is_args$args";
      };
      locations."= /index.php" = {
        fastcgiParams.SCRIPT_FILENAME = "${app}/public/index.php";
        extraConfig = "fastcgi_pass unix:${config.services.phpfpm.pools.planner.socket};";
      };
      locations."~ \\.php$".return = "404";
    };
  };
}
