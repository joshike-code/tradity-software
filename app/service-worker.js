const CACHE_NAME = 'traditi-v2.1.14';
const ASSETS_TO_CACHE = [
    'https://fonts.googleapis.com/css2?family=Inter:ital,opsz,wght@0,14..32,100..900;1,14..32,100..900&display=swap',
    'https://fonts.googleapis.com/css2?family=Red+Hat+Mono:ital,wght@0,300..700;1,300..700&display=swap',
    'https://fonts.googleapis.com/css2?family=Ubuntu:wght@700&family=IBM+Plex+Sans:ital,wght@0,300;0,400;0,500;0,700;1,300;1,400;1,500;1,700&family=IBM+Plex+Mono:ital,wght@0,400;0,700;1,400;1,700&display=swap',
    '/app/static/css/distv2.1.14/my-styles.css',
    '/app/static/css/distv2.1.14/admin-more-styles.css',
    '/app/static/css/distv2.1.14/admin-style.css',
    '/app/static/css/distv2.1.14/loader.css',
    '/app/static/home/1qmk9e72y4r3n.css',
    '/app/static/home/233l4174wl293.css',
    '/app/static/home/home.main.css',
    '/app/static/home/login.3p4es2svjbddf.css',
    '/app/static/home/quill.css',
    '/app/static/options-trader/core.traditi-vendor.3415adda5e6b9414925c.main.css',
    '/app/static/options-trader/core.vendor~7a1b9656.63d29943bf0c4230d216.main.css',
    '/app/static/options-trader/core.vendor~315c8f75.06f63954315464ea210d.main.css',
    '/app/static/options-trader/core.vendor~4744d429.57c1c2e6d0bac94c5cd1.main.css',
    '/app/static/options-trader/core.vendor~2044432d.47563eb813f7a497892b.main.css',
    '/app/static/options-trader/core.vendor~a8368969.f69af4a65160822a3988.main.css',
    '/app/static/options-trader/core.vendor~d5ef20ee.d780030119339588b70d.main.css',
    '/app/static/fonts/1bffadaabf893a1e-s.3-6t-g6q0vh0a.woff2',
    '/app/static/fonts/2bbe8d2671613f1f-s.0k62hbripvv8p.woff2',
    '/app/static/fonts/2c55a0e60120577a-s.0-dom-5bn10r2.woff2',
    '/app/static/fonts/9c72aa0f40e4eef8-s.1y4-pdgsjb-pw.woff2',
    '/app/static/fonts/83afe278b6a6bb3c-s.p.2bn3s6zvc0dyp.woff2',
    '/app/static/fonts/83afe278b6a6bb3c-s.p.45535valc9rzk.woff2',
    '/app/static/fonts/5476f68d60460930-s.2uwcyprjm3xu3.woff2',
    '/app/static/fonts/ad66f9afd8947f86-s.3lvt2whj97whp.woff2',
    '/app/static/fonts/Inter_variable-s.p.3-6ru9ha9le20.woff2',
    '/app/static/images/ask_andy_light.svg',
    '/app/static/images/ask_andy_mobile.svg',
    '/app/static/images/ask_andy.svg',
    '/app/static/images/livechat_button.svg',
    '/app/static/images/free_plan.png',
    '/app/static/images/basic_plan.png',
    '/app/static/images/premium_plan.png',
    '/app/static/images/vip_plan.png',
    '/app/static/images/triangle-warning.webp',
    '/app/static/images/TraditiLightOptions.343fafgahpe04.webp',
    '/app/static/images/TraditiLightMt5Standard.3f3dba6w-c9ve.webp',
    '/app/static/images/user.png',
    '/app/static/images/setup-complete.png',
    '/app/static/images/suzi-avatar-nc.svg',
    '/app/static/images/dep_banner_chart128.png',
    '/app/static/images/dep_banner_chart256.png',
    '/app/static/images/new/deposit_successful.png',
    '/app/static/images/new/transfer_success.png',
    '/app/static/images/new/passkeys_icon.png',
    '/app/',
    '/app/index.html',
    '/app/distv2.1.14/100.bundle.js',
    '/app/distv2.1.14/105.bundle.js',
    '/app/distv2.1.14/1101.bundle.js',
    '/app/distv2.1.14/1163.bundle.js',
    '/app/distv2.1.14/1175.bundle.js',
    '/app/distv2.1.14/1193.bundle.js',
    '/app/distv2.1.14/1221.bundle.js',
    '/app/distv2.1.14/1259.bundle.js',
    '/app/distv2.1.14/126.bundle.js',
    '/app/distv2.1.14/1271.bundle.js',
    '/app/distv2.1.14/130.bundle.js',
    '/app/distv2.1.14/1301.bundle.js',
    '/app/distv2.1.14/1332.bundle.js',
    '/app/distv2.1.14/1341.bundle.js',
    '/app/distv2.1.14/1348.bundle.js',
    '/app/distv2.1.14/1356.bundle.js',
    '/app/distv2.1.14/1376.bundle.js',
    '/app/distv2.1.14/1399.bundle.js',
    '/app/distv2.1.14/1408.bundle.js',
    '/app/distv2.1.14/1510.bundle.js',
    '/app/distv2.1.14/1600.bundle.js',
    '/app/distv2.1.14/1603.bundle.js',
    '/app/distv2.1.14/1627.bundle.js',
    '/app/distv2.1.14/1641.bundle.js',
    '/app/distv2.1.14/1679.bundle.js',
    '/app/distv2.1.14/168.bundle.js',
    '/app/distv2.1.14/1708.bundle.js',
    '/app/distv2.1.14/1730.bundle.js',
    '/app/distv2.1.14/1744.bundle.js',
    '/app/distv2.1.14/182.bundle.js',
    '/app/distv2.1.14/185.bundle.js',
    '/app/distv2.1.14/1851.bundle.js',
    '/app/distv2.1.14/1903.bundle.js',
    '/app/distv2.1.14/1924.bundle.js',
    '/app/distv2.1.14/1935.bundle.js',
    '/app/distv2.1.14/1968.bundle.js',
    '/app/distv2.1.14/1991.bundle.js',
    '/app/distv2.1.14/202.bundle.js',
    '/app/distv2.1.14/2033.bundle.js',
    '/app/distv2.1.14/2034.bundle.js',
    '/app/distv2.1.14/2035.bundle.js',
    '/app/distv2.1.14/2174.bundle.js',
    '/app/distv2.1.14/2252.bundle.js',
    '/app/distv2.1.14/2277.bundle.js',
    '/app/distv2.1.14/2279.bundle.js',
    '/app/distv2.1.14/2392.bundle.js',
    '/app/distv2.1.14/2399.bundle.js',
    '/app/distv2.1.14/2442.bundle.js',
    '/app/distv2.1.14/2477.bundle.js',
    '/app/distv2.1.14/2523.bundle.js',
    '/app/distv2.1.14/2604.bundle.js',
    '/app/distv2.1.14/261.bundle.js',
    '/app/distv2.1.14/2640.bundle.js',
    '/app/distv2.1.14/2642.bundle.js',
    '/app/distv2.1.14/2693.bundle.js',
    '/app/distv2.1.14/2701.bundle.js',
    '/app/distv2.1.14/2704.bundle.js',
    '/app/distv2.1.14/2720.bundle.js',
    '/app/distv2.1.14/274.bundle.js',
    '/app/distv2.1.14/2777.bundle.js',
    '/app/distv2.1.14/2790.bundle.js',
    '/app/distv2.1.14/2793.bundle.js',
    '/app/distv2.1.14/2802.bundle.js',
    '/app/distv2.1.14/2860.bundle.js',
    '/app/distv2.1.14/2936.bundle.js',
    '/app/distv2.1.14/2971.bundle.js',
    '/app/distv2.1.14/2992.bundle.js',
    '/app/distv2.1.14/2999.bundle.js',
    '/app/distv2.1.14/302.bundle.js',
    '/app/distv2.1.14/3035.bundle.js',
    '/app/distv2.1.14/3036.bundle.js',
    '/app/distv2.1.14/3050.bundle.js',
    '/app/distv2.1.14/3075.bundle.js',
    '/app/distv2.1.14/3106.bundle.js',
    '/app/distv2.1.14/3141.bundle.js',
    '/app/distv2.1.14/3171.bundle.js',
    '/app/distv2.1.14/3203.bundle.js',
    '/app/distv2.1.14/3217.bundle.js',
    '/app/distv2.1.14/324.bundle.js',
    '/app/distv2.1.14/3269.bundle.js',
    '/app/distv2.1.14/3284.bundle.js',
    '/app/distv2.1.14/329.bundle.js',
    '/app/distv2.1.14/3298.bundle.js',
    '/app/distv2.1.14/3308.bundle.js',
    '/app/distv2.1.14/3323.bundle.js',
    '/app/distv2.1.14/3356.bundle.js',
    '/app/distv2.1.14/3406.bundle.js',
    '/app/distv2.1.14/3429.bundle.js',
    '/app/distv2.1.14/3465.bundle.js',
    '/app/distv2.1.14/3467.bundle.js',
    '/app/distv2.1.14/3498.bundle.js',
    '/app/distv2.1.14/350.bundle.js',
    '/app/distv2.1.14/3526.bundle.js',
    '/app/distv2.1.14/362.bundle.js',
    '/app/distv2.1.14/3632.bundle.js',
    '/app/distv2.1.14/3732.bundle.js',
    '/app/distv2.1.14/3793.bundle.js',
    '/app/distv2.1.14/3847.bundle.js',
    '/app/distv2.1.14/3860.bundle.js',
    '/app/distv2.1.14/397.bundle.js',
    '/app/distv2.1.14/3984.bundle.js',
    '/app/distv2.1.14/3991.bundle.js',
    '/app/distv2.1.14/3992.bundle.js',
    '/app/distv2.1.14/4029.bundle.js',
    '/app/distv2.1.14/4030.bundle.js',
    '/app/distv2.1.14/4049.bundle.js',
    '/app/distv2.1.14/4104.bundle.js',
    '/app/distv2.1.14/4112.bundle.js',
    '/app/distv2.1.14/4134.bundle.js',
    '/app/distv2.1.14/4135.bundle.js',
    '/app/distv2.1.14/4180.bundle.js',
    '/app/distv2.1.14/4218.bundle.js',
    '/app/distv2.1.14/4327.bundle.js',
    '/app/distv2.1.14/4331.bundle.js',
    '/app/distv2.1.14/4332.bundle.js',
    '/app/distv2.1.14/4357.bundle.js',
    '/app/distv2.1.14/4369.bundle.js',
    '/app/distv2.1.14/4453.bundle.js',
    '/app/distv2.1.14/4470.bundle.js',
    '/app/distv2.1.14/4512.bundle.js',
    '/app/distv2.1.14/4520.bundle.js',
    '/app/distv2.1.14/4545.bundle.js',
    '/app/distv2.1.14/4553.bundle.js',
    '/app/distv2.1.14/4574.bundle.js',
    '/app/distv2.1.14/4594.bundle.js',
    '/app/distv2.1.14/4630.bundle.js',
    '/app/distv2.1.14/466.bundle.js',
    '/app/distv2.1.14/4700.bundle.js',
    '/app/distv2.1.14/4729.bundle.js',
    '/app/distv2.1.14/4745.bundle.js',
    '/app/distv2.1.14/4749.bundle.js',
    '/app/distv2.1.14/4826.bundle.js',
    '/app/distv2.1.14/4830.bundle.js',
    '/app/distv2.1.14/4848.bundle.js',
    '/app/distv2.1.14/4855.bundle.js',
    '/app/distv2.1.14/4940.bundle.js',
    '/app/distv2.1.14/5035.bundle.js',
    '/app/distv2.1.14/5039.bundle.js',
    '/app/distv2.1.14/5096.bundle.js',
    '/app/distv2.1.14/5113.bundle.js',
    '/app/distv2.1.14/5114.bundle.js',
    '/app/distv2.1.14/5119.bundle.js',
    '/app/distv2.1.14/512.bundle.js',
    '/app/distv2.1.14/5127.bundle.js',
    '/app/distv2.1.14/5141.bundle.js',
    '/app/distv2.1.14/5152.bundle.js',
    '/app/distv2.1.14/5162.bundle.js',
    '/app/distv2.1.14/5163.bundle.js',
    '/app/distv2.1.14/5236.bundle.js',
    '/app/distv2.1.14/5313.bundle.js',
    '/app/distv2.1.14/5323.bundle.js',
    '/app/distv2.1.14/5380.bundle.js',
    '/app/distv2.1.14/5385.bundle.js',
    '/app/distv2.1.14/5404.bundle.js',
    '/app/distv2.1.14/5414.bundle.js',
    '/app/distv2.1.14/5490.bundle.js',
    '/app/distv2.1.14/5494.bundle.js',
    '/app/distv2.1.14/5495.bundle.js',
    '/app/distv2.1.14/5534.bundle.js',
    '/app/distv2.1.14/5549.bundle.js',
    '/app/distv2.1.14/5557.bundle.js',
    '/app/distv2.1.14/5563.bundle.js',
    '/app/distv2.1.14/5571.bundle.js',
    '/app/distv2.1.14/5582.bundle.js',
    '/app/distv2.1.14/5630.bundle.js',
    '/app/distv2.1.14/5637.bundle.js',
    '/app/distv2.1.14/5669.bundle.js',
    '/app/distv2.1.14/5686.bundle.js',
    '/app/distv2.1.14/5743.bundle.js',
    '/app/distv2.1.14/5841.bundle.js',
    '/app/distv2.1.14/5848.bundle.js',
    '/app/distv2.1.14/5856.bundle.js',
    '/app/distv2.1.14/5860.bundle.js',
    '/app/distv2.1.14/5868.bundle.js',
    '/app/distv2.1.14/5884.bundle.js',
    '/app/distv2.1.14/5932.bundle.js',
    '/app/distv2.1.14/595.bundle.js',
    '/app/distv2.1.14/5955.bundle.js',
    '/app/distv2.1.14/5988.bundle.js',
    '/app/distv2.1.14/5998.bundle.js',
    '/app/distv2.1.14/6014.bundle.js',
    '/app/distv2.1.14/6016.bundle.js',
    '/app/distv2.1.14/6052.bundle.js',
    '/app/distv2.1.14/6056.bundle.js',
    '/app/distv2.1.14/6069.bundle.js',
    '/app/distv2.1.14/6109.bundle.js',
    '/app/distv2.1.14/6116.bundle.js',
    '/app/distv2.1.14/6152.bundle.js',
    '/app/distv2.1.14/6206.bundle.js',
    '/app/distv2.1.14/6217.bundle.js',
    '/app/distv2.1.14/6230.bundle.js',
    '/app/distv2.1.14/6237.bundle.js',
    '/app/distv2.1.14/6254.bundle.js',
    '/app/distv2.1.14/6271.bundle.js',
    '/app/distv2.1.14/6284.bundle.js',
    '/app/distv2.1.14/6315.bundle.js',
    '/app/distv2.1.14/6320.bundle.js',
    '/app/distv2.1.14/635.bundle.js',
    '/app/distv2.1.14/6362.bundle.js',
    '/app/distv2.1.14/6378.bundle.js',
    '/app/distv2.1.14/6389.bundle.js',
    '/app/distv2.1.14/64.bundle.js',
    '/app/distv2.1.14/6414.bundle.js',
    '/app/distv2.1.14/6449.bundle.js',
    '/app/distv2.1.14/6479.bundle.js',
    '/app/distv2.1.14/6510.bundle.js',
    '/app/distv2.1.14/6514.bundle.js',
    '/app/distv2.1.14/653.bundle.js',
    '/app/distv2.1.14/6577.bundle.js',
    '/app/distv2.1.14/6676.bundle.js',
    '/app/distv2.1.14/6683.bundle.js',
    '/app/distv2.1.14/6751.bundle.js',
    '/app/distv2.1.14/6798.bundle.js',
    '/app/distv2.1.14/680.bundle.js',
    '/app/distv2.1.14/6835.bundle.js',
    '/app/distv2.1.14/6858.bundle.js',
    '/app/distv2.1.14/6859.bundle.js',
    '/app/distv2.1.14/688.bundle.js',
    '/app/distv2.1.14/6880.bundle.js',
    '/app/distv2.1.14/6884.bundle.js',
    '/app/distv2.1.14/694.bundle.js',
    '/app/distv2.1.14/6957.bundle.js',
    '/app/distv2.1.14/6994.bundle.js',
    '/app/distv2.1.14/7025.bundle.js',
    '/app/distv2.1.14/7054.bundle.js',
    '/app/distv2.1.14/7082.bundle.js',
    '/app/distv2.1.14/7105.bundle.js',
    '/app/distv2.1.14/7155.bundle.js',
    '/app/distv2.1.14/7165.bundle.js',
    '/app/distv2.1.14/7199.bundle.js',
    '/app/distv2.1.14/7236.bundle.js',
    '/app/distv2.1.14/726.bundle.js',
    '/app/distv2.1.14/7348.bundle.js',
    '/app/distv2.1.14/7359.bundle.js',
    '/app/distv2.1.14/7375.bundle.js',
    '/app/distv2.1.14/738.bundle.js',
    '/app/distv2.1.14/7390.bundle.js',
    '/app/distv2.1.14/7420.bundle.js',
    '/app/distv2.1.14/7438.bundle.js',
    '/app/distv2.1.14/7466.bundle.js',
    '/app/distv2.1.14/7491.bundle.js',
    '/app/distv2.1.14/7508.bundle.js',
    '/app/distv2.1.14/7516.bundle.js',
    '/app/distv2.1.14/7522.bundle.js',
    '/app/distv2.1.14/7595.bundle.js',
    '/app/distv2.1.14/76.bundle.js',
    '/app/distv2.1.14/7651.bundle.js',
    '/app/distv2.1.14/7687.bundle.js',
    '/app/distv2.1.14/7691.bundle.js',
    '/app/distv2.1.14/7728.bundle.js',
    '/app/distv2.1.14/7731.bundle.js',
    '/app/distv2.1.14/7735.bundle.js',
    '/app/distv2.1.14/7745.bundle.js',
    '/app/distv2.1.14/7821.bundle.js',
    '/app/distv2.1.14/7839.bundle.js',
    '/app/distv2.1.14/7875.bundle.js',
    '/app/distv2.1.14/7881.bundle.js',
    '/app/distv2.1.14/7921.bundle.js',
    '/app/distv2.1.14/7959.bundle.js',
    '/app/distv2.1.14/805.bundle.js',
    '/app/distv2.1.14/8053.bundle.js',
    '/app/distv2.1.14/8054.bundle.js',
    '/app/distv2.1.14/8076.bundle.js',
    '/app/distv2.1.14/8105.bundle.js',
    '/app/distv2.1.14/8113.bundle.js',
    '/app/distv2.1.14/8131.bundle.js',
    '/app/distv2.1.14/8144.bundle.js',
    '/app/distv2.1.14/8164.bundle.js',
    '/app/distv2.1.14/8178.bundle.js',
    '/app/distv2.1.14/8241.bundle.js',
    '/app/distv2.1.14/8246.bundle.js',
    '/app/distv2.1.14/8251.bundle.js',
    '/app/distv2.1.14/8255.bundle.js',
    '/app/distv2.1.14/8330.bundle.js',
    '/app/distv2.1.14/8374.bundle.js',
    '/app/distv2.1.14/8397.bundle.js',
    '/app/distv2.1.14/8421.bundle.js',
    '/app/distv2.1.14/8429.bundle.js',
    '/app/distv2.1.14/8456.bundle.js',
    '/app/distv2.1.14/8512.bundle.js',
    '/app/distv2.1.14/858.bundle.js',
    '/app/distv2.1.14/8596.bundle.js',
    '/app/distv2.1.14/8610.bundle.js',
    '/app/distv2.1.14/8627.bundle.js',
    '/app/distv2.1.14/8683.bundle.js',
    '/app/distv2.1.14/876.bundle.js',
    '/app/distv2.1.14/877.bundle.js',
    '/app/distv2.1.14/8781.bundle.js',
    '/app/distv2.1.14/8816.bundle.js',
    '/app/distv2.1.14/8863.bundle.js',
    '/app/distv2.1.14/8866.bundle.js',
    '/app/distv2.1.14/8881.bundle.js',
    '/app/distv2.1.14/8945.bundle.js',
    '/app/distv2.1.14/8953.bundle.js',
    '/app/distv2.1.14/8982.bundle.js',
    '/app/distv2.1.14/8999.bundle.js',
    '/app/distv2.1.14/90.bundle.js',
    '/app/distv2.1.14/906.bundle.js',
    '/app/distv2.1.14/9064.bundle.js',
    '/app/distv2.1.14/9086.bundle.js',
    '/app/distv2.1.14/914.bundle.js',
    '/app/distv2.1.14/917.bundle.js',
    '/app/distv2.1.14/9171.bundle.js',
    '/app/distv2.1.14/9174.bundle.js',
    '/app/distv2.1.14/9184.bundle.js',
    '/app/distv2.1.14/920.bundle.js',
    '/app/distv2.1.14/9217.bundle.js',
    '/app/distv2.1.14/9219.bundle.js',
    '/app/distv2.1.14/9348.bundle.js',
    '/app/distv2.1.14/9353.bundle.js',
    '/app/distv2.1.14/9396.bundle.js',
    '/app/distv2.1.14/9409.bundle.js',
    '/app/distv2.1.14/9430.bundle.js',
    '/app/distv2.1.14/9432.bundle.js',
    '/app/distv2.1.14/9434.bundle.js',
    '/app/distv2.1.14/9477.bundle.js',
    '/app/distv2.1.14/9517.bundle.js',
    '/app/distv2.1.14/9566.bundle.js',
    '/app/distv2.1.14/9584.bundle.js',
    '/app/distv2.1.14/9605.bundle.js',
    '/app/distv2.1.14/9631.bundle.js',
    '/app/distv2.1.14/9647.bundle.js',
    '/app/distv2.1.14/965.bundle.js',
    '/app/distv2.1.14/9652.bundle.js',
    '/app/distv2.1.14/9706.bundle.js',
    '/app/distv2.1.14/9775.bundle.js',
    '/app/distv2.1.14/9777.bundle.js',
    '/app/distv2.1.14/9780.bundle.js',
    '/app/distv2.1.14/9786.bundle.js',
    '/app/distv2.1.14/98.bundle.js',
    '/app/distv2.1.14/9803.bundle.js',
    '/app/distv2.1.14/9859.bundle.js',
    '/app/distv2.1.14/9870.bundle.js',
    '/app/distv2.1.14/9884.bundle.js',
    '/app/distv2.1.14/9910.bundle.js',
    '/app/distv2.1.14/9944.bundle.js',
    '/app/distv2.1.14/9949.bundle.js',
    '/app/distv2.1.14/9964.bundle.js',
    '/app/distv2.1.14/999.bundle.js',
    '/app/distv2.1.14/9991.bundle.js',
    '/app/distv2.1.14/bundle.js',
    '/app/distv2.1.14/i18n-ar.bundle.js',
    '/app/distv2.1.14/i18n-bn.bundle.js',
    '/app/distv2.1.14/i18n-de.bundle.js',
    '/app/distv2.1.14/i18n-es.bundle.js',
    '/app/distv2.1.14/i18n-fr.bundle.js',
    '/app/distv2.1.14/i18n-it.bundle.js',
    '/app/distv2.1.14/i18n-km.bundle.js',
    '/app/distv2.1.14/i18n-ko.bundle.js',
    '/app/distv2.1.14/i18n-pl.bundle.js',
    '/app/distv2.1.14/i18n-pt.bundle.js',
    '/app/distv2.1.14/i18n-ru.bundle.js',
    '/app/distv2.1.14/i18n-si.bundle.js',
    '/app/distv2.1.14/i18n-sw.bundle.js',
    '/app/distv2.1.14/i18n-th.bundle.js',
    '/app/distv2.1.14/i18n-tr.bundle.js',
    '/app/distv2.1.14/i18n-uz.bundle.js',
    '/app/distv2.1.14/i18n-vi.bundle.js',
    '/app/distv2.1.14/i18n-zh-CN.bundle.js',
    '/app/distv2.1.14/i18n-zh-TW.bundle.js',
    '/app/distv2.1.14/vendors-core-js.bundle.js',
    '/app/distv2.1.14/vendors-country-state-city.bundle.js',
    '/app/distv2.1.14/vendors-lightweight-charts.bundle.js',
    '/app/distv2.1.14/vendors-qrcode.bundle.js'
];

// Install: cache assets in chunks to prevent overwhelming the browser
self.addEventListener('install', event => {
  self.skipWaiting();
  event.waitUntil(
    caches.open(CACHE_NAME).then(async cache => {
      // Split assets into chunks of 20 to avoid overwhelming the browser
      const CHUNK_SIZE = 20;
      const chunks = [];
      
      for (let i = 0; i < ASSETS_TO_CACHE.length; i += CHUNK_SIZE) {
        chunks.push(ASSETS_TO_CACHE.slice(i, i + CHUNK_SIZE));
      }
      
      // Cache each chunk sequentially with error handling
      for (const chunk of chunks) {
        await Promise.allSettled(
          chunk.map(url => 
            cache.add(url).catch(err => {
              console.warn(`Failed to cache ${url}:`, err);
              return Promise.resolve(); // Don't fail the entire installation
            })
          )
        );
        
        // Small delay between chunks to give browser breathing room
        await new Promise(resolve => setTimeout(resolve, 50));
      }
      
      console.log(`Service Worker installed. Cached ${ASSETS_TO_CACHE.length} assets.`);
    }).catch(err => {
      console.error('Service Worker installation failed:', err);
      throw err;
    })
  );
});

// Activate: delete old caches
self.addEventListener('activate', event => {
  event.waitUntil(
    caches.keys().then(keys =>
      Promise.all(
        keys.map(key => {
          if (key !== CACHE_NAME) {
            return caches.delete(key);
          }
        })
      )
    ).then(() => self.clients.claim())
  );
});

// Fetch: try cache first, fallback to network with better error handling
self.addEventListener('fetch', event => {
  const url = new URL(event.request.url);
  
  // Skip non-GET requests, API requests, and dynamic custom extension assets
  if (event.request.method !== 'GET' || url.pathname.includes('/api/') || url.pathname.includes('/custom/')) {
    return; // Don't call event.respondWith() - let browser handle it
  }
  
  // Allow caching for:
  // 1. Same-origin requests
  // 2. Google Fonts (fonts.googleapis.com and fonts.gstatic.com)
  // 3. CDNJS (cdnjs.cloudflare.com)
  const isGoogleFont = url.hostname === 'fonts.googleapis.com' || url.hostname === 'fonts.gstatic.com';
  const isCDNJS = url.hostname === 'cdnjs.cloudflare.com';
  const isSameOrigin = url.origin === self.location.origin;
  
  if (!isSameOrigin && !isGoogleFont && !isCDNJS) {
    return; // Skip other cross-origin requests
  }
  
  // Only cache static assets (CSS, JS, images, fonts, etc.)
  event.respondWith(
    caches.match(event.request).then(response => {
      if (response) {
        return response;
      }
      
      // Clone the request because it can only be used once
      return fetch(event.request.clone()).then(fetchResponse => {
        // Check if valid response (allow 'opaque' for cross-origin fonts)
        if (!fetchResponse || fetchResponse.status !== 200 || 
            (fetchResponse.type !== 'basic' && fetchResponse.type !== 'cors')) {
          return fetchResponse;
        }
        
        // Clone the response because it can only be used once
        const responseToCache = fetchResponse.clone();
        
        // Cache the fetched resource for next time
        caches.open(CACHE_NAME).then(cache => {
          cache.put(event.request, responseToCache);
        });
        
        return fetchResponse;
      }).catch(error => {
        console.error('Fetch failed:', error);
        // Return a custom offline page or response if needed
        throw error;
      });
    })
  );
});