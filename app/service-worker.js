const CACHE_NAME = 'traditi-v2.1.08';
const ASSETS_TO_CACHE = [
    'https://fonts.googleapis.com/css2?family=Inter:ital,opsz,wght@0,14..32,100..900;1,14..32,100..900&display=swap',
    'https://fonts.googleapis.com/css2?family=Red+Hat+Mono:ital,wght@0,300..700;1,300..700&display=swap',
    'https://fonts.googleapis.com/css2?family=Ubuntu:wght@700&family=IBM+Plex+Sans:ital,wght@0,300;0,400;0,500;0,700;1,300;1,400;1,500;1,700&family=IBM+Plex+Mono:ital,wght@0,400;0,700;1,400;1,700&display=swap',
    '/app/static/css/distv2.1.08/my-styles.css',
    '/app/static/css/distv2.1.08/admin-more-styles.css',
    '/app/static/css/distv2.1.08/admin-style.css',
    '/app/static/css/distv2.1.08/loader.css',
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
    '/app/distv2.1.08/100.bundle.js',
    '/app/distv2.1.08/105.bundle.js',
    '/app/distv2.1.08/1101.bundle.js',
    '/app/distv2.1.08/1163.bundle.js',
    '/app/distv2.1.08/1175.bundle.js',
    '/app/distv2.1.08/1221.bundle.js',
    '/app/distv2.1.08/1259.bundle.js',
    '/app/distv2.1.08/126.bundle.js',
    '/app/distv2.1.08/1271.bundle.js',
    '/app/distv2.1.08/130.bundle.js',
    '/app/distv2.1.08/1332.bundle.js',
    '/app/distv2.1.08/1341.bundle.js',
    '/app/distv2.1.08/1348.bundle.js',
    '/app/distv2.1.08/1356.bundle.js',
    '/app/distv2.1.08/1376.bundle.js',
    '/app/distv2.1.08/1399.bundle.js',
    '/app/distv2.1.08/1408.bundle.js',
    '/app/distv2.1.08/1510.bundle.js',
    '/app/distv2.1.08/1600.bundle.js',
    '/app/distv2.1.08/1603.bundle.js',
    '/app/distv2.1.08/1627.bundle.js',
    '/app/distv2.1.08/1641.bundle.js',
    '/app/distv2.1.08/1679.bundle.js',
    '/app/distv2.1.08/168.bundle.js',
    '/app/distv2.1.08/1708.bundle.js',
    '/app/distv2.1.08/1730.bundle.js',
    '/app/distv2.1.08/1744.bundle.js',
    '/app/distv2.1.08/182.bundle.js',
    '/app/distv2.1.08/185.bundle.js',
    '/app/distv2.1.08/1851.bundle.js',
    '/app/distv2.1.08/1903.bundle.js',
    '/app/distv2.1.08/1924.bundle.js',
    '/app/distv2.1.08/1935.bundle.js',
    '/app/distv2.1.08/1968.bundle.js',
    '/app/distv2.1.08/1991.bundle.js',
    '/app/distv2.1.08/2034.bundle.js',
    '/app/distv2.1.08/2035.bundle.js',
    '/app/distv2.1.08/2174.bundle.js',
    '/app/distv2.1.08/2252.bundle.js',
    '/app/distv2.1.08/2277.bundle.js',
    '/app/distv2.1.08/2279.bundle.js',
    '/app/distv2.1.08/2392.bundle.js',
    '/app/distv2.1.08/2399.bundle.js',
    '/app/distv2.1.08/2442.bundle.js',
    '/app/distv2.1.08/2477.bundle.js',
    '/app/distv2.1.08/2523.bundle.js',
    '/app/distv2.1.08/2604.bundle.js',
    '/app/distv2.1.08/261.bundle.js',
    '/app/distv2.1.08/2640.bundle.js',
    '/app/distv2.1.08/2642.bundle.js',
    '/app/distv2.1.08/2693.bundle.js',
    '/app/distv2.1.08/2701.bundle.js',
    '/app/distv2.1.08/2704.bundle.js',
    '/app/distv2.1.08/2720.bundle.js',
    '/app/distv2.1.08/274.bundle.js',
    '/app/distv2.1.08/2777.bundle.js',
    '/app/distv2.1.08/2790.bundle.js',
    '/app/distv2.1.08/2793.bundle.js',
    '/app/distv2.1.08/2802.bundle.js',
    '/app/distv2.1.08/2860.bundle.js',
    '/app/distv2.1.08/2936.bundle.js',
    '/app/distv2.1.08/2971.bundle.js',
    '/app/distv2.1.08/2992.bundle.js',
    '/app/distv2.1.08/2999.bundle.js',
    '/app/distv2.1.08/302.bundle.js',
    '/app/distv2.1.08/3035.bundle.js',
    '/app/distv2.1.08/3036.bundle.js',
    '/app/distv2.1.08/3050.bundle.js',
    '/app/distv2.1.08/3106.bundle.js',
    '/app/distv2.1.08/3141.bundle.js',
    '/app/distv2.1.08/3171.bundle.js',
    '/app/distv2.1.08/3203.bundle.js',
    '/app/distv2.1.08/3217.bundle.js',
    '/app/distv2.1.08/324.bundle.js',
    '/app/distv2.1.08/3269.bundle.js',
    '/app/distv2.1.08/3284.bundle.js',
    '/app/distv2.1.08/329.bundle.js',
    '/app/distv2.1.08/3298.bundle.js',
    '/app/distv2.1.08/3308.bundle.js',
    '/app/distv2.1.08/3323.bundle.js',
    '/app/distv2.1.08/3356.bundle.js',
    '/app/distv2.1.08/3406.bundle.js',
    '/app/distv2.1.08/3429.bundle.js',
    '/app/distv2.1.08/3465.bundle.js',
    '/app/distv2.1.08/3467.bundle.js',
    '/app/distv2.1.08/3498.bundle.js',
    '/app/distv2.1.08/350.bundle.js',
    '/app/distv2.1.08/3526.bundle.js',
    '/app/distv2.1.08/362.bundle.js',
    '/app/distv2.1.08/3632.bundle.js',
    '/app/distv2.1.08/3732.bundle.js',
    '/app/distv2.1.08/3793.bundle.js',
    '/app/distv2.1.08/3847.bundle.js',
    '/app/distv2.1.08/3860.bundle.js',
    '/app/distv2.1.08/397.bundle.js',
    '/app/distv2.1.08/3984.bundle.js',
    '/app/distv2.1.08/3991.bundle.js',
    '/app/distv2.1.08/3992.bundle.js',
    '/app/distv2.1.08/4029.bundle.js',
    '/app/distv2.1.08/4030.bundle.js',
    '/app/distv2.1.08/4049.bundle.js',
    '/app/distv2.1.08/4112.bundle.js',
    '/app/distv2.1.08/4134.bundle.js',
    '/app/distv2.1.08/4135.bundle.js',
    '/app/distv2.1.08/4180.bundle.js',
    '/app/distv2.1.08/4218.bundle.js',
    '/app/distv2.1.08/4327.bundle.js',
    '/app/distv2.1.08/4331.bundle.js',
    '/app/distv2.1.08/4332.bundle.js',
    '/app/distv2.1.08/4357.bundle.js',
    '/app/distv2.1.08/4369.bundle.js',
    '/app/distv2.1.08/4453.bundle.js',
    '/app/distv2.1.08/4470.bundle.js',
    '/app/distv2.1.08/4512.bundle.js',
    '/app/distv2.1.08/4520.bundle.js',
    '/app/distv2.1.08/4545.bundle.js',
    '/app/distv2.1.08/4553.bundle.js',
    '/app/distv2.1.08/4574.bundle.js',
    '/app/distv2.1.08/4594.bundle.js',
    '/app/distv2.1.08/4630.bundle.js',
    '/app/distv2.1.08/466.bundle.js',
    '/app/distv2.1.08/4700.bundle.js',
    '/app/distv2.1.08/4729.bundle.js',
    '/app/distv2.1.08/4745.bundle.js',
    '/app/distv2.1.08/4749.bundle.js',
    '/app/distv2.1.08/4826.bundle.js',
    '/app/distv2.1.08/4830.bundle.js',
    '/app/distv2.1.08/4848.bundle.js',
    '/app/distv2.1.08/4855.bundle.js',
    '/app/distv2.1.08/4940.bundle.js',
    '/app/distv2.1.08/5035.bundle.js',
    '/app/distv2.1.08/5039.bundle.js',
    '/app/distv2.1.08/5096.bundle.js',
    '/app/distv2.1.08/5113.bundle.js',
    '/app/distv2.1.08/5114.bundle.js',
    '/app/distv2.1.08/5119.bundle.js',
    '/app/distv2.1.08/512.bundle.js',
    '/app/distv2.1.08/5127.bundle.js',
    '/app/distv2.1.08/5141.bundle.js',
    '/app/distv2.1.08/5152.bundle.js',
    '/app/distv2.1.08/5162.bundle.js',
    '/app/distv2.1.08/5163.bundle.js',
    '/app/distv2.1.08/5236.bundle.js',
    '/app/distv2.1.08/5313.bundle.js',
    '/app/distv2.1.08/5323.bundle.js',
    '/app/distv2.1.08/5380.bundle.js',
    '/app/distv2.1.08/5385.bundle.js',
    '/app/distv2.1.08/5404.bundle.js',
    '/app/distv2.1.08/5414.bundle.js',
    '/app/distv2.1.08/5490.bundle.js',
    '/app/distv2.1.08/5494.bundle.js',
    '/app/distv2.1.08/5495.bundle.js',
    '/app/distv2.1.08/5534.bundle.js',
    '/app/distv2.1.08/5549.bundle.js',
    '/app/distv2.1.08/5557.bundle.js',
    '/app/distv2.1.08/5563.bundle.js',
    '/app/distv2.1.08/5571.bundle.js',
    '/app/distv2.1.08/5582.bundle.js',
    '/app/distv2.1.08/5630.bundle.js',
    '/app/distv2.1.08/5637.bundle.js',
    '/app/distv2.1.08/5669.bundle.js',
    '/app/distv2.1.08/5686.bundle.js',
    '/app/distv2.1.08/5743.bundle.js',
    '/app/distv2.1.08/5841.bundle.js',
    '/app/distv2.1.08/5848.bundle.js',
    '/app/distv2.1.08/5856.bundle.js',
    '/app/distv2.1.08/5860.bundle.js',
    '/app/distv2.1.08/5884.bundle.js',
    '/app/distv2.1.08/5932.bundle.js',
    '/app/distv2.1.08/595.bundle.js',
    '/app/distv2.1.08/5955.bundle.js',
    '/app/distv2.1.08/5988.bundle.js',
    '/app/distv2.1.08/5998.bundle.js',
    '/app/distv2.1.08/6014.bundle.js',
    '/app/distv2.1.08/6016.bundle.js',
    '/app/distv2.1.08/6035.bundle.js',
    '/app/distv2.1.08/6052.bundle.js',
    '/app/distv2.1.08/6056.bundle.js',
    '/app/distv2.1.08/6069.bundle.js',
    '/app/distv2.1.08/6109.bundle.js',
    '/app/distv2.1.08/6152.bundle.js',
    '/app/distv2.1.08/6206.bundle.js',
    '/app/distv2.1.08/6217.bundle.js',
    '/app/distv2.1.08/6230.bundle.js',
    '/app/distv2.1.08/6237.bundle.js',
    '/app/distv2.1.08/6254.bundle.js',
    '/app/distv2.1.08/6271.bundle.js',
    '/app/distv2.1.08/6284.bundle.js',
    '/app/distv2.1.08/6315.bundle.js',
    '/app/distv2.1.08/6320.bundle.js',
    '/app/distv2.1.08/635.bundle.js',
    '/app/distv2.1.08/6362.bundle.js',
    '/app/distv2.1.08/6378.bundle.js',
    '/app/distv2.1.08/6389.bundle.js',
    '/app/distv2.1.08/64.bundle.js',
    '/app/distv2.1.08/6414.bundle.js',
    '/app/distv2.1.08/6449.bundle.js',
    '/app/distv2.1.08/6479.bundle.js',
    '/app/distv2.1.08/6510.bundle.js',
    '/app/distv2.1.08/6514.bundle.js',
    '/app/distv2.1.08/653.bundle.js',
    '/app/distv2.1.08/6577.bundle.js',
    '/app/distv2.1.08/6676.bundle.js',
    '/app/distv2.1.08/6683.bundle.js',
    '/app/distv2.1.08/6751.bundle.js',
    '/app/distv2.1.08/6798.bundle.js',
    '/app/distv2.1.08/680.bundle.js',
    '/app/distv2.1.08/6835.bundle.js',
    '/app/distv2.1.08/6858.bundle.js',
    '/app/distv2.1.08/6859.bundle.js',
    '/app/distv2.1.08/688.bundle.js',
    '/app/distv2.1.08/6880.bundle.js',
    '/app/distv2.1.08/694.bundle.js',
    '/app/distv2.1.08/6957.bundle.js',
    '/app/distv2.1.08/6994.bundle.js',
    '/app/distv2.1.08/7025.bundle.js',
    '/app/distv2.1.08/7054.bundle.js',
    '/app/distv2.1.08/7082.bundle.js',
    '/app/distv2.1.08/7105.bundle.js',
    '/app/distv2.1.08/7155.bundle.js',
    '/app/distv2.1.08/7165.bundle.js',
    '/app/distv2.1.08/7199.bundle.js',
    '/app/distv2.1.08/7236.bundle.js',
    '/app/distv2.1.08/726.bundle.js',
    '/app/distv2.1.08/7348.bundle.js',
    '/app/distv2.1.08/7359.bundle.js',
    '/app/distv2.1.08/7375.bundle.js',
    '/app/distv2.1.08/738.bundle.js',
    '/app/distv2.1.08/7390.bundle.js',
    '/app/distv2.1.08/7420.bundle.js',
    '/app/distv2.1.08/7438.bundle.js',
    '/app/distv2.1.08/7466.bundle.js',
    '/app/distv2.1.08/7491.bundle.js',
    '/app/distv2.1.08/7508.bundle.js',
    '/app/distv2.1.08/7516.bundle.js',
    '/app/distv2.1.08/7522.bundle.js',
    '/app/distv2.1.08/7595.bundle.js',
    '/app/distv2.1.08/76.bundle.js',
    '/app/distv2.1.08/7651.bundle.js',
    '/app/distv2.1.08/7687.bundle.js',
    '/app/distv2.1.08/7691.bundle.js',
    '/app/distv2.1.08/7728.bundle.js',
    '/app/distv2.1.08/7731.bundle.js',
    '/app/distv2.1.08/7735.bundle.js',
    '/app/distv2.1.08/7745.bundle.js',
    '/app/distv2.1.08/7821.bundle.js',
    '/app/distv2.1.08/7839.bundle.js',
    '/app/distv2.1.08/7875.bundle.js',
    '/app/distv2.1.08/7921.bundle.js',
    '/app/distv2.1.08/7959.bundle.js',
    '/app/distv2.1.08/805.bundle.js',
    '/app/distv2.1.08/8053.bundle.js',
    '/app/distv2.1.08/8054.bundle.js',
    '/app/distv2.1.08/8076.bundle.js',
    '/app/distv2.1.08/8105.bundle.js',
    '/app/distv2.1.08/8113.bundle.js',
    '/app/distv2.1.08/8131.bundle.js',
    '/app/distv2.1.08/8144.bundle.js',
    '/app/distv2.1.08/8164.bundle.js',
    '/app/distv2.1.08/8178.bundle.js',
    '/app/distv2.1.08/8201.bundle.js',
    '/app/distv2.1.08/8241.bundle.js',
    '/app/distv2.1.08/8246.bundle.js',
    '/app/distv2.1.08/8251.bundle.js',
    '/app/distv2.1.08/8255.bundle.js',
    '/app/distv2.1.08/8330.bundle.js',
    '/app/distv2.1.08/8374.bundle.js',
    '/app/distv2.1.08/8397.bundle.js',
    '/app/distv2.1.08/8421.bundle.js',
    '/app/distv2.1.08/8429.bundle.js',
    '/app/distv2.1.08/8456.bundle.js',
    '/app/distv2.1.08/8512.bundle.js',
    '/app/distv2.1.08/858.bundle.js',
    '/app/distv2.1.08/8596.bundle.js',
    '/app/distv2.1.08/8610.bundle.js',
    '/app/distv2.1.08/8627.bundle.js',
    '/app/distv2.1.08/8683.bundle.js',
    '/app/distv2.1.08/876.bundle.js',
    '/app/distv2.1.08/877.bundle.js',
    '/app/distv2.1.08/8781.bundle.js',
    '/app/distv2.1.08/8816.bundle.js',
    '/app/distv2.1.08/8863.bundle.js',
    '/app/distv2.1.08/8866.bundle.js',
    '/app/distv2.1.08/8881.bundle.js',
    '/app/distv2.1.08/8945.bundle.js',
    '/app/distv2.1.08/8953.bundle.js',
    '/app/distv2.1.08/8982.bundle.js',
    '/app/distv2.1.08/8999.bundle.js',
    '/app/distv2.1.08/90.bundle.js',
    '/app/distv2.1.08/906.bundle.js',
    '/app/distv2.1.08/9064.bundle.js',
    '/app/distv2.1.08/9086.bundle.js',
    '/app/distv2.1.08/914.bundle.js',
    '/app/distv2.1.08/917.bundle.js',
    '/app/distv2.1.08/9171.bundle.js',
    '/app/distv2.1.08/9174.bundle.js',
    '/app/distv2.1.08/9184.bundle.js',
    '/app/distv2.1.08/920.bundle.js',
    '/app/distv2.1.08/9217.bundle.js',
    '/app/distv2.1.08/9219.bundle.js',
    '/app/distv2.1.08/9348.bundle.js',
    '/app/distv2.1.08/9353.bundle.js',
    '/app/distv2.1.08/9396.bundle.js',
    '/app/distv2.1.08/9409.bundle.js',
    '/app/distv2.1.08/9430.bundle.js',
    '/app/distv2.1.08/9432.bundle.js',
    '/app/distv2.1.08/9434.bundle.js',
    '/app/distv2.1.08/9477.bundle.js',
    '/app/distv2.1.08/9517.bundle.js',
    '/app/distv2.1.08/9566.bundle.js',
    '/app/distv2.1.08/9584.bundle.js',
    '/app/distv2.1.08/9605.bundle.js',
    '/app/distv2.1.08/9631.bundle.js',
    '/app/distv2.1.08/9647.bundle.js',
    '/app/distv2.1.08/965.bundle.js',
    '/app/distv2.1.08/9652.bundle.js',
    '/app/distv2.1.08/9665.bundle.js',
    '/app/distv2.1.08/9706.bundle.js',
    '/app/distv2.1.08/9775.bundle.js',
    '/app/distv2.1.08/9777.bundle.js',
    '/app/distv2.1.08/9780.bundle.js',
    '/app/distv2.1.08/9786.bundle.js',
    '/app/distv2.1.08/98.bundle.js',
    '/app/distv2.1.08/9803.bundle.js',
    '/app/distv2.1.08/9859.bundle.js',
    '/app/distv2.1.08/9870.bundle.js',
    '/app/distv2.1.08/9884.bundle.js',
    '/app/distv2.1.08/9910.bundle.js',
    '/app/distv2.1.08/9944.bundle.js',
    '/app/distv2.1.08/9949.bundle.js',
    '/app/distv2.1.08/9964.bundle.js',
    '/app/distv2.1.08/999.bundle.js',
    '/app/distv2.1.08/9991.bundle.js',
    '/app/distv2.1.08/bundle.js',
    '/app/distv2.1.08/i18n-ar.bundle.js',
    '/app/distv2.1.08/i18n-bn.bundle.js',
    '/app/distv2.1.08/i18n-de.bundle.js',
    '/app/distv2.1.08/i18n-es.bundle.js',
    '/app/distv2.1.08/i18n-fr.bundle.js',
    '/app/distv2.1.08/i18n-it.bundle.js',
    '/app/distv2.1.08/i18n-km.bundle.js',
    '/app/distv2.1.08/i18n-ko.bundle.js',
    '/app/distv2.1.08/i18n-pl.bundle.js',
    '/app/distv2.1.08/i18n-pt.bundle.js',
    '/app/distv2.1.08/i18n-ru.bundle.js',
    '/app/distv2.1.08/i18n-si.bundle.js',
    '/app/distv2.1.08/i18n-sw.bundle.js',
    '/app/distv2.1.08/i18n-th.bundle.js',
    '/app/distv2.1.08/i18n-tr.bundle.js',
    '/app/distv2.1.08/i18n-uz.bundle.js',
    '/app/distv2.1.08/i18n-vi.bundle.js',
    '/app/distv2.1.08/i18n-zh-CN.bundle.js',
    '/app/distv2.1.08/i18n-zh-TW.bundle.js',
    '/app/distv2.1.08/vendors-core-js.bundle.js',
    '/app/distv2.1.08/vendors-country-state-city.bundle.js',
    '/app/distv2.1.08/vendors-lightweight-charts.bundle.js',
    '/app/distv2.1.08/vendors-qrcode.bundle.js'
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