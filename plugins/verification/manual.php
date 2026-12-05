<?php
/**
 * 人工审核实名认证
 *
 * 客户提交资料后进入后台「实名认证」队列，由管理员核对证件照片与信息后通过或驳回。
 */
return new class extends \plugins\Verification {
    public function info(): array
    {
        return [
            'id' => 'manual',
            'title' => '人工审核',
            'version' => '1.0.0',
            'author' => 'idceasy',
            'description' => '客户上传证件资料后进入后台审核队列，由管理员人工核验。无需第三方接口，适合中小规模业务。',
            'fields' => [
                ['name' => 'notice', 'label' => '提交页提示', 'type' => 'textarea',
                 'help' => '会显示在实名认证表单上方，例如证件拍摄要求、审核时限。'],
            ],
        ];
    }

    public function manual(): bool
    {
        return true;
    }

    public function submit(array $data, array $files = []): array
    {
        return $this->decision('pending', '资料已提交，等待管理员审核');
    }
};
