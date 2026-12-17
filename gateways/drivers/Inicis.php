<?php

namespace Zittme\Modules\Zittme_pay\Gateways\Drivers;

use Zittme\Modules\Zittme_pay\Gateways\Base;
use Zittme\Modules\Zittme_pay\Gateways\Result;
use Zittme\Modules\Zittme_pay\Models\Order;

/**
 * KG이니시스 (PC: INIStdPay 표준결제, 휴대폰·태블릿: INIpay Mobile).
 *
 * 모바일 흐름: dispZittme_payGatewayForm 이 P_ 값으로 mobile.inicis.com 에 폼을 보내고,
 * 이니시스가 P_NEXT_URL(콜백)로 P_STATUS·P_TID·P_REQ_URL 을 돌려주면 approveMobile() 이
 * P_REQ_URL 로 승인한다. 가상계좌 입금은 P_NOTI_URL(procZittme_payNotify)로 온다.
 *
 * 흐름:
 *   1) 결제 화면이 숨은 폼을 만들어 INIStdPay.pay 로 결제창을 띄운다 (buildRequest 값으로)
 *   2) 인증이 끝나면 이니시스가 returnUrl 로 브라우저를 POST 로 돌려보낸다
 *      (resultCode, authToken, authUrl, netCancelUrl 이 실려 온다)
 *   3) 서버가 authUrl 로 승인 요청을 보내야 비로소 돈이 넘어온다 ← approve()
 *
 * 서명: 요청은 oid/price/timestamp 를 NVP 로 이어 SHA256, 승인은 authToken/timestamp.
 * verification 은 같은 문자열에 signKey 를 끼워 넣은 위변조 검증값이다.
 *
 * 주의: authUrl 은 PG 가 알려주는 값이지만 브라우저를 거쳐 오므로, *.inicis.com 도메인일
 * 때만 호출한다 (조작된 콜백으로 우리 서버가 임의 주소를 때리는 것을 막는다).
 *
 * 취소는 별도 체계(INIAPI)라 API 키를 따로 받는다.
 * 테스트: mid INIpayTest / signKey SU5JTElURV9UUklQTEVERVNfS0VZU1RS / INIAPI key ItEQKi3rY7uvDS8l
 */
class Inicis extends Base
{
	protected const SDK_LIVE = 'https://stdpay.inicis.com/stdjs/INIStdPay.js';
	protected const SDK_TEST = 'https://stgstdpay.inicis.com/stdjs/INIStdPay.js';
	protected const CLOSE_LIVE = 'https://stdpay.inicis.com/stdjs/INIStdPay_close.js';
	protected const CLOSE_TEST = 'https://stgstdpay.inicis.com/stdjs/INIStdPay_close.js';
	protected const REFUND_URL = 'https://iniapi.inicis.com/api/v1/refund';
	protected const MOBILE_PAY_URL = 'https://mobile.inicis.com/smart/payment/';
	public const MOBILE_METHODS = ['CARD', 'BANK', 'VBANK', 'MOBILE'];

	/**
	 * 모바일 가상계좌 입금 통보를 보내는 이니시스 서버 (이니시스 매뉴얼 노티서비스 방화벽 정보).
	 */
	protected const NOTI_IPS = ['203.238.37.15', '183.109.71.153'];

	public function getName(): string
	{
		return 'inicis';
	}

	public function isConfigured(): bool
	{
		// API 키는 취소·환불에 쓴다. 없으면 결제만 되고 환불이 막히므로 여기서 함께 본다
		return trim((string)$this->config->inicis_mid) !== ''
			&& trim((string)$this->config->inicis_sign_key) !== ''
			&& trim((string)$this->config->inicis_api_key) !== '';
	}

	public function requiresClientPayment(): bool
	{
		return !self::isMobileDevice();
	}

	public function requiresRedirect(): bool
	{
		return self::isMobileDevice();
	}

	public function getClientScript(): string
	{
		if (self::isMobileDevice())
		{
			return '';
		}
		return ($this->config->test_mode === 'Y') ? self::SDK_TEST : self::SDK_LIVE;
	}

	/**
	 * 결제창 닫기 스크립트. closeUrl 은 결제창 iframe 안에서 열리므로 이 스크립트만 실어 결제창을 닫는다.
	 * iframe 안에서는 세션 쿠키가 오지 않아 다른 화면으로 보내면 로그인 화면이 결제창 안에 뜬다.
	 */
	public function getCloseScript(): string
	{
		return ($this->config->test_mode === 'Y') ? self::CLOSE_TEST : self::CLOSE_LIVE;
	}

	/**
	 * INIStdPay 는 휴대폰·태블릿 브라우저에서 결제를 거부하므로 그 기기는 INIpay Mobile 로 보낸다.
	 */
	public static function isMobileDevice(): bool
	{
		return \Zittme\Framework\UA::isMobile();
	}

	/**
	 * 모바일 결제수단. 관리자 설정값이 목록에 없으면 카드로 본다.
	 */
	public function getMobileMethod(): string
	{
		$method = strtoupper(trim((string)($this->config->inicis_mobile_method ?? '')));
		return in_array($method, self::MOBILE_METHODS, true) ? $method : 'CARD';
	}

	/**
	 * 모바일 결제창으로 넘어가는 중간 화면 주소. 결제창은 POST 로만 열리므로 이 화면이 폼을 자동 전송한다.
	 */
	public function buildRedirect(object $order, string $state): array
	{
		return [
			'redirect_url' => Base::buildActionUrl('dispZittme_payGatewayForm', [
				'gateway' => 'inicis',
				'state' => $state,
			]),
		];
	}

	/**
	 * INIpay Mobile 결제창 폼.
	 *
	 * P_NEXT_URL 로 돌아오는 값(P_STATUS, P_TID, P_REQ_URL)으로 approve() 가 승인한다.
	 * P_NOTI_URL 은 가상계좌 입금 통보를 받는다.
	 *
	 * @param object $order
	 * @param string $state
	 * @return array ['action' => 주소, 'charset' => 폼 전송 인코딩, 'fields' => 값]
	 */
	public function buildGatewayForm(object $order, string $state): array
	{
		$oid = (string)$order->order_code;
		$method = $this->getMobileMethod();

		$fields = [
			'P_INI_PAYMENT' => $method,
			'P_MID' => trim((string)$this->config->inicis_mid),
			'P_OID' => $oid,
			'P_AMT' => (string)(int)$order->amount,
			'P_GOODS' => mb_substr((string)$order->title, 0, 40) ?: $oid,
			'P_UNAME' => mb_substr((string)$order->payer_name, 0, 30),
			'P_MOBILE' => preg_replace('/[^0-9]/', '', (string)$order->payer_phone),
			'P_EMAIL' => (string)$order->payer_email,
			'P_NEXT_URL' => Base::buildActionUrl('procZittme_payCallback', [
				'gateway' => 'inicis',
				'state' => $state,
			]),
			'P_NOTI_URL' => Base::buildActionUrl('procZittme_payNotify', [
				'gateway' => 'inicis',
			]),
			'P_RETURN_URL' => Base::buildActionUrl('dispZittme_payResult', [
				'pay_ticket' => $state,
				'order_code' => $oid,
			]),
			'P_CHARSET' => 'utf8',
			'P_RESERVED' => 'below1000=Y&apprun_check=Y&vbank_receipt=Y',
		];
		if ($method === 'MOBILE')
		{
			$fields['P_HPP_METHOD'] = '2';
		}

		return [
			'action' => self::MOBILE_PAY_URL,
			'charset' => 'EUC-KR',
			'fields' => $fields,
		];
	}

	/**
	 * P_NEXT_URL 로 돌아온 값이 취소·실패인지. 실패면 사용자에게 보일 문구를 돌려준다.
	 */
	public function callbackFailure(array $params): ?string
	{
		if (!isset($params['P_STATUS']) || $params['P_STATUS'] === '00')
		{
			return null;
		}
		$message = trim(self::toUtf8((string)($params['P_RMESG1'] ?? '')));
		return $message !== '' ? $message : lang('zittme_pay.msg_payment_cancelled');
	}

	/**
	 * 결제창 폼에 넣을 값. pay.js 가 숨은 폼을 만들어 INIStdPay.pay 를 부른다.
	 *
	 * @param object $order
	 * @param string $state 티켓 state
	 * @return array
	 */
	public function buildRequest(object $order, string $state = ''): array
	{
		$state = $state !== '' ? $state : (string)\Context::get('pay_state');

		$mid = trim((string)$this->config->inicis_mid);
		$sign_key = trim((string)$this->config->inicis_sign_key);
		$oid = (string)$order->order_code;
		$price = (int)$order->amount;
		$timestamp = (string)round(microtime(true) * 1000);

		return [
			'sdkUrl' => $this->getClientScript(),
			'fields' => [
				'version' => '1.0',
				'gopaymethod' => 'Card',
				'mid' => $mid,
				'oid' => $oid,
				'price' => $price,
				'timestamp' => $timestamp,
				'use_chkfake' => 'Y',
				// NVP 알파벳 순 정렬, 마지막 & 없음, 공백 없음 — 이니시스 서명 규약
				'signature' => hash('sha256', 'oid=' . $oid . '&price=' . $price . '&timestamp=' . $timestamp),
				'verification' => hash('sha256', 'oid=' . $oid . '&price=' . $price . '&signKey=' . $sign_key . '&timestamp=' . $timestamp),
				'mKey' => hash('sha256', $sign_key),
				'currency' => 'WON',
				'goodname' => mb_substr((string)$order->title, 0, 40) ?: $oid,
				'buyername' => (string)$order->payer_name,
				'buyertel' => preg_replace('/[^0-9]/', '', (string)$order->payer_phone),
				'buyeremail' => (string)$order->payer_email,
				'returnUrl' => Base::buildActionUrl('procZittme_payCallback', [
					'gateway' => 'inicis',
					'state' => $state,
				]),
				'closeUrl' => Base::buildActionUrl('procZittme_payCallback', [
					'gateway' => 'inicis',
					'state' => $state,
					'close' => '1',
				]),
				'acceptmethod' => 'below1000',
			],
		];
	}

	/**
	 * 서버 승인 (authUrl POST).
	 *
	 * @param object $order
	 * @param array $params 콜백 값 (resultCode, authToken, authUrl)
	 * @return Result
	 */
	public function approve(object $order, array $params): Result
	{
		if (isset($params['P_STATUS']) || isset($params['P_REQ_URL']))
		{
			return $this->approveMobile($order, $params);
		}

		if (trim((string)($params['resultCode'] ?? '')) !== '0000')
		{
			return Result::fail(lang('zittme_pay.msg_payment_not_completed') . ' (' . (string)($params['resultCode'] ?? '') . ')');
		}

		$auth_token = trim((string)($params['authToken'] ?? ''));
		$auth_url = trim((string)($params['authUrl'] ?? ''));
		if ($auth_token === '' || !$this->isInicisUrl($auth_url))
		{
			return Result::fail(lang('zittme_pay.msg_missing_payment_key'));
		}

		$mid = trim((string)$this->config->inicis_mid);
		$sign_key = trim((string)$this->config->inicis_sign_key);
		$timestamp = (string)round(microtime(true) * 1000);

		[$ok, $status_code, $body, $parsed] = $this->request($auth_url, 'POST', [
			'mid' => $mid,
			'authToken' => $auth_token,
			'timestamp' => $timestamp,
			'signature' => hash('sha256', 'authToken=' . $auth_token . '&timestamp=' . $timestamp),
			'verification' => hash('sha256', 'authToken=' . $auth_token . '&signKey=' . $sign_key . '&timestamp=' . $timestamp),
			'charset' => 'UTF-8',
			'format' => 'JSON',
		], ['Content-Type' => 'application/x-www-form-urlencoded']);

		if (!$ok)
		{
			// 승인 요청 자체가 실패하면 결제가 붕 뜰 수 있다. 망취소로 되돌린다.
			$this->netCancel($params, $order);
			return Result::fail($this->errorMessage($parsed, $status_code), ['raw' => $body]);
		}

		$result_code = (string)($parsed['resultCode'] ?? '');
		$tid = (string)($parsed['tid'] ?? '');
		$total = (int)($parsed['TotPrice'] ?? 0);

		if ($result_code !== '0000')
		{
			return Result::fail($this->errorMessage($parsed, $status_code), ['tid' => $tid, 'raw' => $body]);
		}

		// PG 가 확인해 준 금액이 우리 주문 금액과 다르면 승인으로 인정하지 않고 망취소한다.
		if ($total !== (int)$order->amount)
		{
			$this->netCancel($params, $order);
			return Result::fail(lang('zittme_pay.msg_amount_mismatch'), [
				'tid' => $tid,
				'amount' => $total,
				'raw' => $body,
			]);
		}

		$extra = [];
		if (!empty($parsed['VACT_Num']))
		{
			// 가상계좌 발급 — 입금 전이므로 pending 이다
			$extra['vbank'] = [
				'bank' => (string)($parsed['VACT_BankCode'] ?? ''),
				'account' => (string)($parsed['VACT_Num'] ?? ''),
				'holder' => (string)($parsed['VACT_Name'] ?? ''),
				'due_date' => (string)($parsed['VACT_Date'] ?? ''),
			];
		}

		return Result::ok([
			'message' => lang('zittme_pay.msg_approve_success'),
			'tid' => $tid,
			'amount' => $total,
			'pay_method' => (string)($parsed['payMethod'] ?? ''),
			'status' => !empty($extra['vbank']) ? Order::STATUS_PENDING : Order::STATUS_PAID,
			'raw' => $body,
			'extra' => $extra,
		]);
	}

	/**
	 * 모바일 승인 (P_REQ_URL 로 P_MID·P_TID POST). 응답은 key=value& 형식이다.
	 *
	 * 승인 뒤 주문번호·금액이 우리 주문과 다르면 결제를 인정하지 않고 INIAPI 로 바로 취소한다.
	 */
	protected function approveMobile(object $order, array $params): Result
	{
		$failure = $this->callbackFailure($params);
		if ($failure !== null)
		{
			return Result::fail($failure);
		}

		$tid = trim((string)($params['P_TID'] ?? ''));
		$req_url = trim((string)($params['P_REQ_URL'] ?? ''));
		if ($tid === '' || !$this->isInicisUrl($req_url))
		{
			return Result::fail(lang('zittme_pay.msg_missing_payment_key'));
		}
		if (isset($params['P_AMT']) && (int)$params['P_AMT'] !== (int)$order->amount)
		{
			return Result::fail(lang('zittme_pay.msg_amount_mismatch'), ['tid' => $tid]);
		}

		[$ok, $status_code, $body] = $this->request($req_url, 'POST', [
			'P_MID' => trim((string)$this->config->inicis_mid),
			'P_TID' => $tid,
		], ['Content-Type' => 'application/x-www-form-urlencoded']);

		$body = self::toUtf8($body);
		$parsed = self::parseNvp($body);

		if (!$ok)
		{
			return Result::fail($this->mobileErrorMessage($parsed, $status_code), ['tid' => $tid, 'raw' => $body]);
		}
		if ((string)($parsed['P_STATUS'] ?? '') !== '00')
		{
			return Result::fail($this->mobileErrorMessage($parsed, $status_code), ['tid' => $tid, 'raw' => $body]);
		}

		$approved_tid = (string)($parsed['P_TID'] ?? $tid);
		$total = (int)($parsed['P_AMT'] ?? 0);
		$type = strtoupper((string)($parsed['P_TYPE'] ?? ''));
		$pay_method = self::mobilePayMethod($type);

		if ($total !== (int)$order->amount || (string)($parsed['P_OID'] ?? '') !== (string)$order->order_code)
		{
			$this->refundMismatch($order, $approved_tid, $pay_method);
			return Result::fail(lang('zittme_pay.msg_amount_mismatch'), [
				'tid' => $approved_tid,
				'amount' => $total,
				'raw' => $body,
			]);
		}

		$extra = [];
		if ($type === 'VBANK')
		{
			$due = trim((string)($parsed['P_VACT_DATE'] ?? '')) . trim((string)($parsed['P_VACT_TIME'] ?? ''));
			$due_time = $due !== '' ? strtotime(substr($due . '000000', 0, 8) . ' ' . substr($due . '000000', 8, 6)) : false;
			$extra['vbank'] = [
				'bank' => (string)($parsed['P_FN_NM'] ?? ($parsed['P_VACT_BANK_CODE'] ?? '')),
				'account' => (string)($parsed['P_VACT_NUM'] ?? ''),
				'holder' => (string)($parsed['P_VACT_NAME'] ?? ''),
				'due_date' => $due_time ? date('Y-m-d H:i:s', $due_time) : '',
			];
		}

		return Result::ok([
			'message' => lang('zittme_pay.msg_approve_success'),
			'tid' => $approved_tid,
			'amount' => $total,
			'pay_method' => $pay_method,
			'status' => $type === 'VBANK' ? Order::STATUS_PENDING : Order::STATUS_PAID,
			'raw' => $body,
			'extra' => $extra,
		]);
	}

	/**
	 * 모바일 가상계좌 입금 통보 (P_NOTI_URL). 이니시스는 본문이 OK 가 아니면 같은 통보를 다시 보낸다.
	 *
	 * 이니시스는 조회 API 가 없어 본문을 재조회할 수 없다. 대신 보낸 서버 IP, 입금 대기 중인 주문,
	 * 발급 때 받아 둔 거래번호(P_TID), 금액이 모두 맞을 때만 입금으로 인정한다.
	 *
	 * @param array $post 통보 본문
	 * @param string $ip 보낸 서버 주소
	 * @return array ['order' => 주문 또는 null, 'result' => Result 또는 null, 'reply' => 응답 본문, 'note' => 기록용]
	 */
	public function handleNotify(array $post, string $ip): array
	{
		$post = array_map(static function ($value) {
			return is_scalar($value) ? self::toUtf8((string)$value) : '';
		}, $post);

		if (!in_array($ip, self::NOTI_IPS, true))
		{
			return ['order' => null, 'result' => null, 'reply' => 'FAIL', 'note' => 'rejected ip: ' . $ip];
		}

		$order = Order::getByCode((string)($post['P_OID'] ?? ''));
		if (!$order || $order->gateway !== 'inicis')
		{
			return ['order' => null, 'result' => null, 'reply' => 'OK', 'note' => 'unknown order'];
		}

		$noti_status = (string)($post['P_STATUS'] ?? '');
		$noti_type = strtoupper((string)($post['P_TYPE'] ?? ''));
		if ($noti_status === '00' && $noti_type !== 'VBANK' && $noti_type !== '')
		{
			return $this->handleApprovedNotify($order, $post, $noti_type);
		}

		if ($noti_status !== '02' || $noti_type !== 'VBANK')
		{
			return ['order' => $order, 'result' => null, 'reply' => 'OK', 'note' => 'not a deposit: ' . ($post['P_STATUS'] ?? '')];
		}

		if ($order->status === Order::STATUS_PAID && (string)$order->pg_tid === (string)($post['P_TID'] ?? ''))
		{
			return ['order' => $order, 'result' => null, 'reply' => 'OK', 'note' => 'duplicate deposit ignored'];
		}

		if ($order->status !== Order::STATUS_PENDING
			|| (string)$order->pg_tid === ''
			|| (string)$order->pg_tid !== (string)($post['P_TID'] ?? '')
			|| (int)($post['P_AMT'] ?? 0) !== (int)$order->amount)
		{
			return ['order' => $order, 'result' => null, 'reply' => 'OK', 'note' => 'deposit mismatch'];
		}

		return [
			'order' => $order,
			'result' => Result::ok([
				'message' => lang('zittme_pay.msg_approve_success'),
				'tid' => (string)$order->pg_tid,
				'amount' => (int)$order->amount,
				'pay_method' => 'vbank',
				'status' => Order::STATUS_PAID,
			]),
			'reply' => 'OK',
			'note' => 'deposit',
		];
	}

	/**
	 * ISP·계좌이체처럼 이니시스가 직접 승인하고 P_NEXT_URL 대신 P_NOTI_URL 로만 결과를 알려 주는 결제.
	 * 이 통보를 버리면 돈은 빠져나갔는데 주문은 미결로 남아 구매자가 다시 결제하게 된다.
	 */
	protected function handleApprovedNotify(object $order, array $post, string $type): array
	{
		$tid = trim((string)($post['P_TID'] ?? ''));
		if ($tid === '')
		{
			return ['order' => $order, 'result' => null, 'reply' => 'OK', 'note' => 'approval without tid'];
		}
		if ((string)$order->pg_tid === $tid && !$order->is_open)
		{
			return ['order' => $order, 'result' => null, 'reply' => 'OK', 'note' => 'duplicate approval ignored'];
		}
		if ((int)($post['P_AMT'] ?? 0) !== (int)$order->amount)
		{
			return ['order' => $order, 'result' => null, 'reply' => 'OK', 'note' => 'approval amount mismatch: ' . $tid];
		}
		if (!$order->is_open)
		{
			return [
				'order' => $order,
				'result' => null,
				'reply' => 'OK',
				'note' => 'second payment on settled order: ' . $tid,
				'duplicate_tid' => $tid,
				'duplicate_pay_method' => self::mobilePayMethod($type),
			];
		}

		return [
			'order' => $order,
			'result' => Result::ok([
				'message' => lang('zittme_pay.msg_approve_success'),
				'tid' => $tid,
				'amount' => (int)$order->amount,
				'pay_method' => self::mobilePayMethod($type),
				'status' => Order::STATUS_PAID,
			]),
			'reply' => 'OK',
			'note' => 'approval',
		];
	}

	/**
	 * 승인은 됐지만 우리 주문과 맞지 않는 결제를 되돌린다. 실패해도 조용히 넘어간다.
	 */
	protected function refundMismatch(object $order, string $tid, string $pay_method): void
	{
		if ($tid === '')
		{
			return;
		}
		$target = clone $order;
		$target->pg_tid = $tid;
		$target->pay_method = $pay_method;
		$target->cancelled_amount = 0;
		$this->cancel($target, lang('zittme_pay.msg_amount_mismatch'));
	}

	protected static function mobilePayMethod(string $type): string
	{
		$map = [
			'CARD' => 'card',
			'ISP' => 'card',
			'BANK' => 'bank',
			'VBANK' => 'vbank',
			'MOBILE' => 'hpp',
		];
		return $map[$type] ?? strtolower($type);
	}

	protected static function parseNvp(string $body): array
	{
		$parsed = [];
		foreach (explode('&', trim($body)) as $pair)
		{
			if ($pair === '' || strpos($pair, '=') === false)
			{
				continue;
			}
			[$key, $value] = explode('=', $pair, 2);
			$parsed[trim($key)] = trim($value);
		}
		return $parsed;
	}

	protected static function toUtf8(string $text): string
	{
		if ($text === '' || mb_check_encoding($text, 'UTF-8'))
		{
			return $text;
		}
		return (string)mb_convert_encoding($text, 'UTF-8', 'CP949');
	}

	protected function mobileErrorMessage(array $parsed, int $status_code): string
	{
		$message = trim((string)($parsed['P_RMESG1'] ?? ''));
		$code = trim((string)($parsed['P_STATUS'] ?? ''));
		if ($message !== '')
		{
			return $code !== '' ? ($message . ' (' . $code . ')') : $message;
		}
		if ($status_code === 0)
		{
			return lang('zittme_pay.msg_pg_unreachable');
		}
		return lang('zittme_pay.msg_pg_error') . ' (HTTP ' . $status_code . ')';
	}

	/**
	 * (부분)취소 — INIAPI refund.
	 *
	 * @param object $order
	 * @param string $reason
	 * @param int $amount 0 이면 전액
	 * @return Result
	 */
	public function cancel(object $order, string $reason, int $amount = 0): Result
	{
		$tid = trim((string)$order->pg_tid);
		$api_key = trim((string)$this->config->inicis_api_key);
		if ($tid === '' || $api_key === '')
		{
			return Result::fail(lang('zittme_pay.msg_missing_payment_key'));
		}

		$mid = trim((string)$this->config->inicis_mid);
		$timestamp = date('YmdHis');
		$client_ip = (string)($_SERVER['SERVER_ADDR'] ?? '127.0.0.1');
		$reason = mb_substr($reason !== '' ? $reason : lang('zittme_pay.cancel_default_reason'), 0, 100);
		// 승인 때 받아 둔 결제수단. 해시 대상이라 비우면 인증이 어긋난다
		$paymethod = self::payMethodCode((string)($order->pay_method ?? ''));

		$partial = ($amount > 0 && $amount < (int)$order->amount);
		$type = $partial ? 'PartialRefund' : 'Refund';

		$params = [
			'type' => $type,
			'paymethod' => $paymethod,
			'timestamp' => $timestamp,
			'clientIp' => $client_ip,
			'mid' => $mid,
			'tid' => $tid,
			'msg' => $reason,
		];

		// hashData = SHA512(INIAPI키 + type + paymethod + timestamp + clientIp + mid + tid)
		// 부분취소는 뒤에 price + confirmPrice 가 더 붙는다
		$plain = $api_key . $type . $paymethod . $timestamp . $client_ip . $mid . $tid;
		if ($partial)
		{
			$price = (string)$amount;
			$confirm = (string)((int)$order->amount - (int)$order->cancelled_amount - $amount);
			$params['price'] = $price;
			$params['confirmPrice'] = $confirm;
			$plain .= $price . $confirm;
		}
		$params['hashData'] = hash('sha512', $plain);

		// NVP(form) 전송이다. JSON 은 받지 않는다
		[$ok, $status_code, $body, $parsed] = $this->request(self::REFUND_URL, 'POST', $params, [
			'Content-Type' => 'application/x-www-form-urlencoded;charset=utf-8',
		]);

		if (!$ok || (string)($parsed['resultCode'] ?? '') !== '00')
		{
			return Result::fail($this->errorMessage($parsed, $status_code), ['tid' => $tid, 'raw' => $body]);
		}

		return Result::ok([
			'message' => lang('zittme_pay.msg_cancel_success'),
			'tid' => $tid,
			'amount' => $amount > 0 ? $amount : (int)$order->amount,
			'status' => $partial ? Order::STATUS_PARTIAL_CANCELLED : Order::STATUS_CANCELLED,
			'raw' => $body,
		]);
	}

	/**
	 * 승인 응답의 payMethod 를 INIAPI 가 쓰는 지불수단 코드로 맞춘다.
	 * 모르는 값이면 카드로 본다 — 표준결제에서 가장 흔하다.
	 */
	protected static function payMethodCode(string $stored): string
	{
		$map = [
			'card' => 'Card',
			'vbank' => 'Vbank',
			'directbank' => 'Bank',
			'bank' => 'Bank',
			'hpp' => 'HPP',
			'phone' => 'HPP',
		];
		return $map[strtolower(trim($stored))] ?? 'Card';
	}

	/**
	 * 단건 조회. 이니시스 표준결제는 범용 조회 API 가 따로 없어 지원하지 않는다.
	 * 웹훅도 쓰지 않으므로(가상계좌 입금 통지는 별도 계약) 호출될 일이 없다.
	 *
	 * @param string $tid
	 * @return Result
	 */
	public function query(string $tid): Result
	{
		return Result::fail(lang('zittme_pay.msg_unknown_pg_status'));
	}

	/**
	 * 망취소 — 승인 통신이 깨졌을 때 인증 건을 되돌린다. 실패해도 조용히 넘어간다
	 * (이미 실패 처리 중이므로 여기서 또 죽으면 안 된다).
	 */
	protected function netCancel(array $params, object $order): void
	{
		$cancel_url = trim((string)($params['netCancelUrl'] ?? ''));
		$auth_token = trim((string)($params['authToken'] ?? ''));
		if (!$this->isInicisUrl($cancel_url) || $auth_token === '')
		{
			return;
		}

		$sign_key = trim((string)$this->config->inicis_sign_key);
		$timestamp = (string)round(microtime(true) * 1000);
		$this->request($cancel_url, 'POST', [
			'mid' => trim((string)$this->config->inicis_mid),
			'authToken' => $auth_token,
			'timestamp' => $timestamp,
			'signature' => hash('sha256', 'authToken=' . $auth_token . '&timestamp=' . $timestamp),
			'verification' => hash('sha256', 'authToken=' . $auth_token . '&signKey=' . $sign_key . '&timestamp=' . $timestamp),
			'charset' => 'UTF-8',
			'format' => 'JSON',
		], ['Content-Type' => 'application/x-www-form-urlencoded']);
	}

	/**
	 * 이니시스 도메인인지. PG 가 준 주소라도 브라우저를 거쳐 오므로 반드시 확인한다.
	 */
	protected function isInicisUrl(string $url): bool
	{
		$host = (string)parse_url($url, \PHP_URL_HOST);
		$scheme = (string)parse_url($url, \PHP_URL_SCHEME);
		return $scheme === 'https' && ($host === 'inicis.com' || str_ends_with($host, '.inicis.com'));
	}

	protected function errorMessage(array $parsed, int $status_code): string
	{
		$message = trim((string)($parsed['resultMsg'] ?? ''));
		$code = trim((string)($parsed['resultCode'] ?? ''));

		if ($message !== '')
		{
			return $code !== '' ? ($message . ' (' . $code . ')') : $message;
		}
		if ($status_code === 0)
		{
			return lang('zittme_pay.msg_pg_unreachable');
		}
		return lang('zittme_pay.msg_pg_error') . ' (HTTP ' . $status_code . ')';
	}
}
