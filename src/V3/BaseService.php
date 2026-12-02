<?php

namespace WeChatPay\V3;

use Exception;

class BaseService
{
    //SDK版本号
    static $VERSION = "1.4.8";

    static $GATEWAY = "https://api.mch.weixin.qq.com";

    //应用APPID
    protected $appId;

    //商户号
    protected $mchId;

    //商户APIv3密钥
    protected $apiKey;

    //子商户号
    protected $subMchId;

    //子商户公众账号ID
    protected $subAppId;

    //是否电商收付通
    protected $ecommerce;


    //「商户API私钥」文件路径
    protected $merchantPrivateKeyFilePath;

    //「商户API证书」的「证书序列号」
    protected $merchantCertificateSerial;

    //「微信支付公钥」文件路径
    protected $platformPublicKeyFilePath;

    //「微信支付平台证书」文件路径
    protected $platformCertificateFilePath;

    //微信支付公钥/平台证书序列号
    protected $platformCertificateSerial;

    //商户API私钥
    protected $merchantPrivateKeyInstance;

    //微信支付公钥/平台证书（发起请求时使用，平台证书取最新生效的）
    protected $platformPublicKeyInstance;

    //所有可用的平台证书 [序列号 => ['key' => 公钥, 'time' => 生效时间]]
    protected $platformCertificates = [];

    //是否国际版商户
    private $isGlobal = false;

    //是否使用微信支付公钥模式
    private $usePublicKey = false;

    //是否已加载过平台证书
    private $platformCertificateLoaded = false;

    private $download_cert = false;

	/**
	 * @param array $config 微信支付配置信息
	 * @throws Exception
	 */
    public function __construct(array $config)
    {
        if (empty($config['appid'])) {
            throw new \InvalidArgumentException('应用APPID不能为空');
        }
        if (empty($config['mchid'])) {
            throw new \InvalidArgumentException("商户号不能为空");
        }
        if (empty($config['apikey'])) {
            throw new \InvalidArgumentException("商户APIv3密钥不能为空");
        }
        if (strlen($config['apikey']) != 32) {
            throw new \InvalidArgumentException("无效的商户APIv3密钥");
        }
        if (empty($config['merchantPrivateKeyFilePath'])) {
            throw new \InvalidArgumentException("商户API私钥路径不能为空");
        }
        if (empty($config['merchantCertificateSerial'])) {
            throw new \InvalidArgumentException("商户API证书序列号不能为空");
        }
        if (!file_exists($config['merchantPrivateKeyFilePath'])) {
            throw new \InvalidArgumentException("商户API私钥文件不存在");
        }
        $this->appId = $config['appid'];
        $this->mchId = $config['mchid'];
        $this->apiKey = $config['apikey'];
        $this->merchantPrivateKeyFilePath = $config['merchantPrivateKeyFilePath'];
        $this->merchantCertificateSerial = $config['merchantCertificateSerial'];
        if (isset($config['platformPublicKeyFilePath'])) {
            $this->platformPublicKeyFilePath = $config['platformPublicKeyFilePath'];
        }
        $this->platformCertificateFilePath = $config['platformCertificateFilePath'] ?? null;
        $this->platformCertificateSerial = $config['platformCertificateSerial'] ?? null;
        if (isset($config['sub_mchid'])) {
            $this->subMchId = $config['sub_mchid'];
        }
        if (isset($config['sub_appid'])) {
            $this->subAppId = $config['sub_appid'];
        }
        if (isset($config['ecommerce'])) {
            $this->ecommerce = $config['ecommerce'];
        }
        if (isset($config['isGlobal'])) {
            $this->isGlobal = $config['isGlobal'];
        }

        $this->initCertificate();
    }

    /**
     * 初始化证书与私钥
     * @throws Exception
     */
    private function initCertificate()
    {
        //读取商户API私钥
        $this->merchantPrivateKeyInstance = openssl_pkey_get_private(file_get_contents($this->merchantPrivateKeyFilePath));
        if (!$this->merchantPrivateKeyInstance) {
            throw new Exception("商户API私钥错误");
        }
        //读取微信支付公钥或平台证书
        if (!empty($this->platformPublicKeyFilePath) && file_exists($this->platformPublicKeyFilePath) && !empty($this->platformCertificateSerial)) {
            $this->loadPlatformPublicKey();
        } else {
            $this->loadPlatformCertificate();
        }
    }

    /**
     * 加载微信支付公钥
     * @throws Exception
     */
    private function loadPlatformPublicKey()
    {
        $publicKey = file_get_contents($this->platformPublicKeyFilePath);
        $this->platformPublicKeyInstance = openssl_pkey_get_public($publicKey);
        if (!$this->platformPublicKeyInstance) {
            throw new Exception("微信支付公钥错误");
        }
        $this->usePublicKey = true;
    }

    /**
     * 加载微信支付平台证书（本地缓存文件可包含多个证书）
     * @throws Exception
     */
    private function loadPlatformCertificate()
    {
        $this->platformCertificateLoaded = true;
        if (!empty($this->platformCertificateFilePath) && file_exists($this->platformCertificateFilePath)) {
            $certificates = $this->parseCertificates((string)file_get_contents($this->platformCertificateFilePath));
            if (empty($certificates)) {
                throw new Exception("微信支付平台证书错误");
            }
            $this->addPlatformCertificates($certificates);
        } else {
            $this->downloadCertificate();
        }
    }

    /**
     * 下载微信支付平台证书（保存全部可用证书）
     * @throws Exception
     */
    private function downloadCertificate()
    {
        $this->platformCertificateLoaded = true;
        $result = $this->execute('GET', $this->isGlobal ? '/v3/global/certificates' : '/v3/certificates');
        $certificates = [];
        if (isset($result['data']) && is_array($result['data'])) {
            foreach ($result['data'] as $item) {
                if (!isset($item['encrypt_certificate']) || !is_array($item['encrypt_certificate'])) continue;
                $encert = $item['encrypt_certificate'];
                $certificate = $this->decryptToString($encert['ciphertext'] ?? '', $encert['nonce'] ?? '', $encert['associated_data'] ?? '');
                if (!$certificate) {
                    throw new Exception('微信支付平台证书解密失败');
                }
                $parsed = $this->parseCertificates($certificate);
                if (empty($parsed)) continue;
                $certificates[] = $parsed[0];
            }
        }
        if (empty($certificates)) {
            throw new Exception('微信支付平台证书获取失败');
        }

        //按生效时间倒序保存，最新的证书在前
        usort($certificates, function ($a, $b) {
            return $b['time'] <=> $a['time'];
        });
        if (!empty($this->platformCertificateFilePath)) {
            $content = implode("\n", array_column($certificates, 'pem')) . "\n";
            if (!file_put_contents($this->platformCertificateFilePath, $content)) {
                throw new Exception('微信支付平台证书保存失败，可能无文件写入权限');
            }
        }
        $this->addPlatformCertificates($certificates);
        $this->download_cert = true;
    }

    /**
     * 解析PEM内容中的所有平台证书
     * @param string $content PEM内容
     * @return array [['serial' => 序列号, 'key' => 公钥, 'time' => 生效时间, 'pem' => 证书内容], ...]
     */
    private function parseCertificates(string $content): array
    {
        $certificates = [];
        if (!preg_match_all('/-----BEGIN CERTIFICATE-----.+?-----END CERTIFICATE-----/s', $content, $matches)) {
            return $certificates;
        }
        foreach ($matches[0] as $pem) {
            $cert_info = openssl_x509_parse($pem);
            if (!$cert_info || empty($cert_info['serialNumberHex'])) continue;
            $publicKey = openssl_pkey_get_public($pem);
            if (!$publicKey) continue;
            $certificates[] = [
                'serial' => (string)$cert_info['serialNumberHex'],
                'key' => $publicKey,
                'time' => (int)($cert_info['validFrom_time_t'] ?? 0),
                'pem' => $pem,
            ];
        }
        return $certificates;
    }

    /**
     * 添加平台证书，并将最新生效的证书设为发起请求时使用的证书
     * @param array $certificates parseCertificates返回的证书列表
     */
    private function addPlatformCertificates(array $certificates)
    {
        foreach ($certificates as $cert) {
            $this->platformCertificates[$cert['serial']] = ['key' => $cert['key'], 'time' => $cert['time']];
        }
        //微信支付公钥模式下，发起请求仍使用微信支付公钥
        if ($this->usePublicKey) return;

        $latestSerial = null;
        $latestTime = -1;
        foreach ($this->platformCertificates as $serial => $cert) {
            if ($cert['time'] > $latestTime) {
                $latestTime = $cert['time'];
                $latestSerial = (string)$serial;
            }
        }
        if ($latestSerial !== null) {
            $this->platformCertificateSerial = $latestSerial;
            $this->platformPublicKeyInstance = $this->platformCertificates[$latestSerial]['key'];
        }
    }

    /**
     * 根据序列号查找已加载的微信支付公钥/平台证书公钥
     * @param string $serial 微信支付公钥ID/平台证书序列号
     * @return mixed|null
     */
    private function findPlatformPublicKey(string $serial)
    {
        if ($this->usePublicKey && $serial === (string)$this->platformCertificateSerial) {
            return $this->platformPublicKeyInstance;
        }
        if (isset($this->platformCertificates[$serial])) {
            return $this->platformCertificates[$serial]['key'];
        }
        return null;
    }

    /**
     * 根据序列号获取验签用的公钥，本地没有时自动加载/下载平台证书
     * @param string $serial 微信支付公钥ID/平台证书序列号
     * @return mixed
     * @throws Exception
     */
    protected function getVerifyPublicKey(string $serial)
    {
        $publicKey = $this->findPlatformPublicKey($serial);
        if ($publicKey) return $publicKey;

        if (substr($serial, 0, 11) == 'PUB_KEY_ID_') {
            throw new Exception('微信支付公钥ID不匹配');
        }
        if (!$this->platformCertificateLoaded) {
            $this->loadPlatformCertificate();
            $publicKey = $this->findPlatformPublicKey($serial);
            if ($publicKey) return $publicKey;
        }
        if (!$this->download_cert) {
            $this->downloadCertificate();
            $publicKey = $this->findPlatformPublicKey($serial);
            if ($publicKey) return $publicKey;
        }
        throw new Exception('平台证书序列号不匹配');
    }


	/**
	 * 请求接口并解析返回数据
	 * @param string $method 请求方式 GET POST PUT
	 * @param string $path 请求路径
	 * @param array $params 请求参数
	 * @param bool $cert 是否包含平台公钥序列号
	 * @return mixed
	 * @throws Exception
	 */
    public function execute(string $method, string $path, array $params = [], bool $cert = false)
    {
        $url = self::$GATEWAY . $path;
        $body = '';
        if ($method == 'GET' || $method == 'DELETE') {
            if (count($params) > 0) {
                $url .= '?' . http_build_query($params);
            }
        } elseif(!empty($params)) {
            $body = json_encode($params);
        }

        $authorization = $this->getAuthorization($method, $url, $body);
        $header[] = 'Accept: application/json';
        $header[] = 'Authorization: WECHATPAY2-SHA256-RSA2048 ' . $authorization;
        if ($cert) {
            $header[] = 'Wechatpay-Serial: ' . $this->platformCertificateSerial;
        }
        if ($method == 'POST' || $method == 'PUT') {
            $header[] = 'Content-Type: application/json';
        }

        [$httpCode, $header, $response] = $this->curl($method, $url, $header, $body);
        $result = json_decode($response, true);
        if ($httpCode >= 200 && $httpCode <= 299) {
            if ($path != '/v3/certificates' && $path != '/v3/global/certificates' && !$this->checkResponseSign($response, $header)) {
                throw new Exception("微信支付返回数据验签失败");
            }
            return $result;
        }
        throw new WeChatPayException($result, $httpCode);
    }

	/**
	 * 下载账单/图片
	 * @param string $download_url 下载地址
	 * @return mixed
	 * @throws Exception
	 */
    public function download(string $download_url)
    {
        $method = 'GET';
        $authorization = $this->getAuthorization($method, $download_url);
        $header[] = 'Authorization: WECHATPAY2-SHA256-RSA2048 ' . $authorization;
        [$httpCode, $header, $response] = $this->curl($method, $download_url, $header);
        if ($httpCode >= 200 && $httpCode <= 299) {
            return $response;
        } else {
            $result = json_decode($response, true);
            throw new WeChatPayException($result, $httpCode);
        }
    }

	/**
	 * 上传文件
	 * @param string $path 请求路径
	 * @param string $file_path 本地文件路径
	 * @param string $file_name 文件名
	 * @return mixed
	 * @throws Exception
	 */
    public function upload(string $path, string $file_path, string $file_name)
    {
        $url = self::$GATEWAY . $path;
        if (!file_exists($file_path)) {
            throw new Exception("文件不存在");
        }
        $meta = [
            'filename' => $file_name,
            'sha256' => hash_file("sha256", $file_path)
        ];
        $meta_json = json_encode($meta);
        $params = [
            'file' => new \CURLFile($file_path, '', $file_name),
            'meta' => $meta_json
        ];
        
        $authorization = $this->getAuthorization('POST', $url, $meta_json);
        $header[] = 'Accept: application/json';
        $header[] = 'Authorization: WECHATPAY2-SHA256-RSA2048 ' . $authorization;
        [$httpCode, $header, $response] = $this->curl('POST', $url, $header, $params);
        $result = json_decode($response, true);
        if ($httpCode >= 200 && $httpCode <= 299) {
            if (!$this->checkResponseSign($response, $header)) {
                throw new Exception("微信支付返回数据验签失败");
            }
            return $result;
        }
        throw new WeChatPayException($result, $httpCode);
    }

    /**
     * 返回数据验签
     * @param string $body 返回内容
     * @param string $header 返回头部
     * @return bool
     * @throws Exception
     */
    protected function checkResponseSign(string $body, string $header): bool
    {
        $signature = $this->getHeaderValue($header, 'Wechatpay-Signature');
        $nonce = $this->getHeaderValue($header, 'Wechatpay-Nonce');
        $timestamp = $this->getHeaderValue($header, 'Wechatpay-Timestamp');
        $serial = $this->getHeaderValue($header, 'Wechatpay-Serial');

        if ($signature === '' || $nonce === '' || $timestamp === '' || $serial === '') return false;

        //根据返回的序列号自动选择对应的微信支付公钥/平台证书
        $publicKey = $this->getVerifyPublicKey($serial);

        return $this->checkSign($timestamp, $nonce, $body, $signature, $publicKey);
    }

    /**
     * 从原始响应头中获取指定头部的值（不区分大小写）
     * @param string $header 原始响应头
     * @param string $name 头部名称
     * @return string
     */
    protected function getHeaderValue(string $header, string $name): string
    {
        if (preg_match('/^' . preg_quote($name, '/') . ':[ \t]*(.*?)[ \t]*\r?$/mi', $header, $matches)) {
            return $matches[1];
        }
        return '';
    }

    /**
     * 验证签名
     * @param string $timestamp 应答时间戳
     * @param string $nonce 应答随机串
     * @param string $body 应答报文主体
     * @param string $signature 应答签名
     * @param mixed $publicKey 验签公钥，为空时使用当前微信支付公钥/平台证书
     * @return bool
     */
    protected function checkSign(string $timestamp, string $nonce, string $body, string $signature, $publicKey = null): bool
    {
        if (!$publicKey) $publicKey = $this->platformPublicKeyInstance;
        if (!$publicKey) return false;
        $message = $timestamp . "\n" . $nonce . "\n" . $body . "\n";
        $result = openssl_verify($message, base64_decode($signature), $publicKey, OPENSSL_ALGO_SHA256);
        return $result === 1;
    }

    /**
     * 生成签名
     * @param array $arr - 待签名数组
     * @return string
     */
    protected function makeSign(array $arr): string
    {
        $message = implode("\n", array_merge($arr, ['']));
        openssl_sign($message, $sign, $this->merchantPrivateKeyInstance, OPENSSL_ALGO_SHA256);
        return base64_encode($sign);
    }

    /**
     * 生成authorization
     * @param string $method 请求方式 GET POST PUT
     * @param string $url 请求URL
     * @param string $body 请求内容 GET时留空
     */
    protected function getAuthorization(string $method, string $url, string $body = ''): string
    {
        $url_values = parse_url($url);
        $url = $url_values['path'] . (isset($url_values['query']) ? ('?' . $url_values['query']) : '');
        $timestamp = (string)time();
        $nonce = $this->getNonceStr();
        $sign = $this->makeSign([$method, $url, $timestamp, $nonce, $body]);
	    return sprintf('mchid="%s",nonce_str="%s",timestamp="%d",serial_no="%s",signature="%s"', $this->mchId, $nonce, $timestamp, $this->merchantCertificateSerial, $sign);
    }

	/**
	 * 异步回调处理
	 * @return array 回调解密后的数据
	 * @throws Exception
	 */
    public function notify(): array
    {
        $inWechatpaySignature = self::serverString('HTTP_WECHATPAY_SIGNATURE');
        $inWechatpayTimestamp = self::serverString('HTTP_WECHATPAY_TIMESTAMP');
        $inWechatpaySerial = self::serverString('HTTP_WECHATPAY_SERIAL');
        $inWechatpayNonce = self::serverString('HTTP_WECHATPAY_NONCE');
        $inBody = file_get_contents('php://input');

        if (empty($inBody)) {
            throw new Exception('no data');
        }
        if ($inWechatpaySignature === '' || $inWechatpayTimestamp === '' || $inWechatpaySerial === '' || $inWechatpayNonce === '') {
            throw new Exception('缺少签名信息');
        }
        // 根据回调的序列号自动选择对应的微信支付公钥/平台证书
        $publicKey = $this->getVerifyPublicKey($inWechatpaySerial);

        // 使用微信支付公钥/平台证书验签
        if (!$this->checkSign($inWechatpayTimestamp, $inWechatpayNonce, $inBody, $inWechatpaySignature, $publicKey)) {
            throw new Exception('签名校验失败');
        }

        // 转换通知的JSON文本消息为PHP Array数组
        $inBodyArray = json_decode($inBody, true);
        $resource = is_array($inBodyArray) && isset($inBodyArray['resource']) && is_array($inBodyArray['resource']) ? $inBodyArray['resource'] : null;
        if (!$resource || !isset($resource['ciphertext'], $resource['nonce'])) {
            throw new Exception('通知数据格式错误');
        }
        // 加密文本消息解密
        $inBodyResource = $this->decryptToString((string)$resource['ciphertext'], (string)$resource['nonce'], (string)($resource['associated_data'] ?? ''));
        if (!$inBodyResource) {
            throw new Exception('数据解密失败');
        }
        // 把解密后的文本转换为PHP Array数组
        $data = json_decode($inBodyResource, true);
        if (!is_array($data)) {
            throw new Exception('解密数据解析失败');
        }
        return $data;
    }

    /**
     * 获取$_SERVER中的字符串值
     * @param string $key
     * @return string
     */
    private static function serverString(string $key): string
    {
        return isset($_SERVER[$key]) && is_string($_SERVER[$key]) ? trim($_SERVER[$key]) : '';
    }

    /**
     * 回复通知
     * @param bool $isSuccess 是否成功
     * @param string|null $msg 失败原因
     */
    public function replyNotify(bool $isSuccess = true, ?string $msg = '', bool $return = false)
    {
        $data = [];
        if ($isSuccess) {
            $data['code'] = 'SUCCESS';
        } else {
            @header("HTTP/1.1 499 Error");
            $data['code'] = 'FAIL';
            $data['message'] = $msg;
        }
        if ($return) return $data;
        $json = json_encode($data, JSON_UNESCAPED_UNICODE);
        echo $json;
    }


    /**
     * 产生随机字符串，不长于32位
     * @param int $length
     * @return string 产生的随机字符串
     */
    protected function getNonceStr(int $length = 32): string
    {
        $chars = "abcdefghijklmnopqrstuvwxyz0123456789";
        $str = "";
        for ($i = 0; $i < $length; $i++) {
            $str .= substr($chars, mt_rand(0, strlen($chars) - 1), 1);
        }
        return $str;
    }

    /**
     * 敏感信息RSA加密
     * @param $str
     * @return string|bool
     */
    public function rsaEncrypt($str)
    {
        if (openssl_public_encrypt($str, $encrypted, $this->platformPublicKeyInstance, OPENSSL_PKCS1_OAEP_PADDING)) {
	        return base64_encode($encrypted);
        }
        return false;
    }

    /**
     * 敏感信息RSA解密
     * @param $str
     * @return string|bool
     */
    public function rsaDecrypt($str)
    {
        if (openssl_private_decrypt(base64_decode($str), $decrypted, $this->merchantPrivateKeyInstance, OPENSSL_PKCS1_OAEP_PADDING)) {
            return $decrypted;
        }
        return false;
    }

	/**
	 * 解密AEAD AES 256gcm密文
	 * @param string $ciphertext AES GCM cipher text
	 * @param string $nonceStr AES GCM nonce
	 * @param string $associatedData AES GCM additional authentication data
	 *
	 * @return string|bool Decrypted string on success or FALSE on failure
	 * @throws Exception
	 */
    protected function decryptToString(string $ciphertext, string $nonceStr, string $associatedData)
    {
        $ciphertext = base64_decode($ciphertext);
        if (strlen($ciphertext) <= 16) {
            return false;
        }

        if (function_exists('sodium_crypto_aead_aes256gcm_is_available') && sodium_crypto_aead_aes256gcm_is_available()) {
            return sodium_crypto_aead_aes256gcm_decrypt($ciphertext, $associatedData, $nonceStr, $this->apiKey);
        }
        if (PHP_VERSION_ID >= 70100 && in_array('aes-256-gcm', openssl_get_cipher_methods())) {
            $ctext = substr($ciphertext, 0, -16);
            $authTag = substr($ciphertext, -16);

            return openssl_decrypt($ctext, 'aes-256-gcm', $this->apiKey, OPENSSL_RAW_DATA, $nonceStr, $authTag, $associatedData);
        }

        throw new Exception('AEAD_AES_256_GCM需要PHP 7.1以上或者安装libsodium-php');
    }

	/**
	 * 发起curl请求
	 * @param string $method 请求方式 GET POST PUT
	 * @param string $url 请求URL
	 * @param array $header 请求头部
	 * @param null $body POST内容
	 * @param int $timeout 超时时间
	 * @return array [http状态码,响应头部,响应数据]
	 * @throws Exception
	 */
    protected function curl(string $method, string $url, array $header, $body = null, int $timeout = 10): array
    {
        $ch = curl_init();
        $curlVersion = curl_version();
        $osRelease = function_exists('php_uname') ? php_uname('r') : '';
        $ua = "wechatpay-php/" . self::$VERSION . " curl/" . $curlVersion['version'] . " (" . PHP_OS . "/" . $osRelease . ") PHP/" . PHP_VERSION;

        curl_setopt($ch, CURLOPT_TIMEOUT, $timeout);
        curl_setopt($ch, CURLOPT_URL, $url);
        curl_setopt($ch, CURLOPT_HTTPHEADER, $header);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, false);
        curl_setopt($ch, CURLOPT_USERAGENT, $ua);
        curl_setopt($ch, CURLOPT_HEADER, true);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        if ($method == 'POST') {
            curl_setopt($ch, CURLOPT_POST, true);
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        } elseif ($method == 'PUT') {
            curl_setopt($ch, CURLOPT_CUSTOMREQUEST, 'PUT');
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        } elseif ($method == 'DELETE') {
            curl_setopt($ch, CURLOPT_CUSTOMREQUEST, 'DELETE');
        }
        $data = curl_exec($ch);
        if (curl_errno($ch) > 0) {
            $errmsg = curl_error($ch);
            throw new Exception($errmsg, 0);
        }
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $headerSize = curl_getinfo($ch, CURLINFO_HEADER_SIZE);
        $header = substr((string)$data, 0, $headerSize);
        $body = (string)substr((string)$data, $headerSize);
        return [$httpCode, $header, $body];
    }
}
