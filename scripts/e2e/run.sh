#!/bin/bash
# Demo-environment browser e2e. Restores .env afterwards.
set -e
pkill -f "artisan serve" || true
export PATH=~/mm/bin:$PATH DB_PORT=${DB_PORT:-3307}
cd ~/dalil; cp .env /tmp/env.bak; ~/mysql-start.sh >/dev/null 2>&1; sleep 6
sed -i "/^KYC_HMAC_KEY=/d" .env; echo "KYC_HMAC_KEY=demo-key-for-local-screenshots-only-0123456789" >> .env
php artisan storage:link --force >/dev/null 2>&1
php artisan config:clear >/dev/null 2>&1; php artisan migrate:fresh --seed --force >/dev/null 2>&1
php artisan db:seed --class=DemoUsersSeeder --force >/dev/null 2>&1
php artisan db:seed --class=DemoPlacesSeeder --force >/dev/null 2>&1
php -r 'require "vendor/autoload.php";$a=require "bootstrap/app.php";$a->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$acct=App\Models\BusinessAccount::first();App\Models\Place::find(1)->update(["claimed_business_account_id"=>$acct->id]);
$u=App\Models\User::where("email","user@dalil.test")->first();
App\Models\Review::create(["place_id"=>1,"user_id"=>$u->id,"rating"=>5,"body"=>"مكان ممتاز","status"=>\App\Enums\ModerationStatus::Published]);
$mk=function($f){$im=imagecreatetruecolor(640,400);$bg=imagecolorallocate($im,140,60,30);imagefilledrectangle($im,0,0,640,400,$bg);$w=imagecolorallocate($im,255,255,255);imagestring($im,5,230,185,"DEMO PHOTO",$w);imagejpeg($im,$f,90);};$mk("/tmp/photo-upload.jpg");'
mkdir -p /downloads/e2e
(php artisan serve --host=127.0.0.1 --port=8899 >/tmp/e2e-serve.log 2>&1 &); sleep 4
cd ~/shots && NODE_PATH=$HOME/shots/node_modules node $HOME/dalil/scripts/e2e/flows.cjs; RC=$?
pkill -f "artisan serve" || true; cp /tmp/env.bak ~/dalil/.env
exit $RC
